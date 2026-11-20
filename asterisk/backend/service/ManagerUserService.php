<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Asterisk\ManagerUserName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Platform AMI/ARI users for CRM/wallboards, stored per tenant. Not the platform
 * CaptainPBX client (asterisk_settings) and not SIP secrets.
 */
final class ManagerUserService
{
    private const AMI_READ = ['call', 'cdr', 'reporting', 'dtmf', 'user', 'agent', 'log', 'verbose'];
    private const AMI_WRITE = ['call', 'originate', 'reporting'];
    private const AMI_FORBIDDEN = ['system', 'command', 'config', 'acli', 'all'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly SecretBox $secrets,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly ApplyState $applyState,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.read');
        if ($this->current->context()->isTenant()) {
            $ctx = $this->current->requireTenant();
            $out = [];
            foreach ($this->factory->tenant('asterisk_manager_users', $ctx)->all() as $row) {
                $out[] = $this->publicRow($row, false, $ctx->tenantId());
            }

            return $out;
        }
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('asterisk_manager_users', $ctx)->all() as $row) {
                $out[] = $this->publicRow($row, false, (string) $tenant['id']);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id, bool $revealSecret = false): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.read');
        $found = $this->locate($id);

        return $this->publicRow($found['row'], $revealSecret, $found['ctx']->tenantId());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.write');
        $ctx = $this->writeContext($payload);
        $kind = strtolower(trim((string) ($payload['kind'] ?? '')));
        $label = strtolower(trim((string) ($payload['label'] ?? '')));
        $this->validator->assert(
            ['kind' => $kind, 'label' => $label],
            ['kind' => ['required', 'string'], 'label' => ['required', 'string']],
        );
        if (!in_array($kind, ['ami', 'ari'], true)) {
            throw new ValidationException(['kind' => ['invalid']]);
        }
        if (!preg_match('/^[a-z][a-z0-9]{1,31}$/', $label)) {
            throw new ValidationException(['label' => ['format']]);
        }
        if (in_array($label, ['captain', 'admin', 'root', 'asterisk', 'system', 'platform'], true)) {
            throw new ValidationException(['label' => ['reserved']]);
        }
        if ($this->factory->tenant('asterisk_manager_users', $ctx)->where(['kind' => $kind, 'label' => $label]) !== []) {
            throw new ValidationException(['label' => ['unique']]);
        }
        $slug = $this->requireSlug($ctx);
        $username = $kind === 'ami'
            ? ManagerUserName::ami($slug, $label)
            : ManagerUserName::ari($slug, $label);
        $plain = isset($payload['secret']) && is_string($payload['secret']) && $payload['secret'] !== ''
            ? $payload['secret']
            : bin2hex(random_bytes(16));
        if (!preg_match('/^[A-Za-z0-9._+-]{8,128}$/', $plain)) {
            throw new ValidationException(['secret' => ['format']]);
        }
        $permit = trim((string) ($payload['permit'] ?? '127.0.0.1/255.255.255.255'));
        if (!preg_match('#^[0-9.]+/[0-9.]+$#', $permit)) {
            throw new ValidationException(['permit' => ['format']]);
        }
        $privileges = $this->normalizePrivileges($kind, $payload['privileges'] ?? null);
        $id = $this->factory->tenant('asterisk_manager_users', $ctx)->insert([
            'kind' => $kind,
            'label' => $label,
            'username' => $username,
            'secret_enc' => $this->secrets->encrypt($plain),
            'permit' => $permit,
            'privileges' => json_encode($privileges, JSON_THROW_ON_ERROR),
            'status' => 'active',
            'apply_state' => 'pending',
        ]);
        $this->log->info('Asterisk', 'manager_user.create', 'Created tenant ' . $kind . ' user ' . $username);
        $this->applyState->markPending();

        return $this->get($id, true);
    }

    public function setStatus(string $id, string $status): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.write');
        $found = $this->locate($id);
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new ValidationException(['status' => ['invalid']]);
        }
        $ctx = $found['ctx'];
        $this->factory->tenant('asterisk_manager_users', $ctx)->update($id, [
            'status' => $status,
            'apply_state' => 'pending',
        ]);
        $this->applyState->markPending();

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function rotateSecret(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.write');
        $found = $this->locate($id);
        $plain = bin2hex(random_bytes(16));
        $ctx = $found['ctx'];
        $this->factory->tenant('asterisk_manager_users', $ctx)->update($id, [
            'secret_enc' => $this->secrets->encrypt($plain),
            'apply_state' => 'pending',
        ]);
        $this->log->info('Asterisk', 'manager_user.secret', 'Rotated tenant manager secret');
        $this->applyState->markPending();

        return $this->get($id, true);
    }

    public function delete(string $id): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.users.write');
        $found = $this->locate($id);
        $ctx = $found['ctx'];
        $this->factory->tenant('asterisk_manager_users', $ctx)->delete($id);
        $this->applyState->markPending();
    }

    /**
     * All tenants, for manager.conf / ari.conf compilers.
     *
     * @return list<array<string, mixed>>
     */
    public function compileRows(): array
    {
        $out = [];
        $unreadable = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('asterisk_manager_users', $ctx)->all() as $row) {
                if ((string) $row['status'] !== 'active') {
                    continue;
                }
                $priv = json_decode((string) $row['privileges'], true);
                $enc = (string) ($row['secret_enc'] ?? '');
                try {
                    $secret = $enc === '' ? '' : $this->secrets->decrypt($enc);
                } catch (\Throwable) {
                    $unreadable[] = (string) $row['username'];
                    continue;
                }
                $out[] = [
                    'kind' => $row['kind'],
                    'username' => $row['username'],
                    'secret' => $secret,
                    'permit' => $row['permit'],
                    'privileges' => is_array($priv) ? $priv : [],
                    'tenant_slug' => $tenant['slug'],
                ];
            }
        }
        if ($unreadable !== []) {
            throw new \RuntimeException(
                'Cannot decrypt AMI/ARI secrets for users: ' . implode(', ', array_values(array_unique($unreadable)))
                . '. Recreate those manager users, then Sync & Apply again.',
            );
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeContext(array $payload): TenantContext
    {
        if ($this->current->context()->isTenant()) {
            return $this->current->requireTenant();
        }
        $tenantId = trim((string) ($payload['tenant_id'] ?? ''));
        if ($tenantId === '' || !$this->tenants->exists($tenantId)) {
            throw new ValidationException(['tenant_id' => ['required']]);
        }

        return TenantContext::forTenant($tenantId);
    }

    /**
     * @return array{ctx: TenantContext, row: array<string, mixed>}
     */
    private function locate(string $id): array
    {
        if ($this->current->context()->isTenant()) {
            $ctx = $this->current->requireTenant();
            $row = $this->factory->tenant('asterisk_manager_users', $ctx)->find($id);
            if ($row === null) {
                throw new NotFoundException('Manager user not found');
            }

            return ['ctx' => $ctx, 'row' => $row];
        }
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $row = $this->factory->tenant('asterisk_manager_users', $ctx)->find($id);
            if ($row !== null) {
                return ['ctx' => $ctx, 'row' => $row];
            }
        }

        throw new NotFoundException('Manager user not found');
    }

    private function requireSlug(TenantContext $ctx): string
    {
        $slug = $this->tenants->slug($ctx->tenantId());
        if ($slug === null || $slug === '') {
            throw new NotFoundException('Tenant not found');
        }

        return $slug;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row, bool $revealSecret = false, ?string $tenantId = null): array
    {
        $priv = json_decode((string) $row['privileges'], true);
        $tenantId ??= $this->current->context()->tenantIdOrNull();

        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'label' => $row['label'],
            'username' => $row['username'],
            'permit' => $row['permit'],
            'privileges' => is_array($priv) ? $priv : [],
            'status' => $row['status'],
            'apply_state' => $row['apply_state'],
            'secret' => $revealSecret ? $this->secrets->decrypt((string) $row['secret_enc']) : null,
            'tenant_id' => $tenantId,
            'tenant_slug' => $tenantId !== null ? $this->tenants->slug($tenantId) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePrivileges(string $kind, mixed $raw): array
    {
        if ($kind === 'ari') {
            $readOnly = is_array($raw) ? !empty($raw['read_only']) : false;

            return ['read_only' => $readOnly];
        }
        $read = is_array($raw) && isset($raw['read']) ? (string) $raw['read'] : 'call,cdr,reporting';
        $write = is_array($raw) && isset($raw['write']) ? (string) $raw['write'] : 'call,originate';

        return [
            'read' => $this->sanitizeAmiClasses($read, self::AMI_READ),
            'write' => $this->sanitizeAmiClasses($write, self::AMI_WRITE),
        ];
    }

    /**
     * @param list<string> $allow
     */
    private function sanitizeAmiClasses(string $raw, array $allow): string
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $cls = strtolower(trim($part));
            if ($cls === '' || in_array($cls, self::AMI_FORBIDDEN, true)) {
                continue;
            }
            if (in_array($cls, $allow, true)) {
                $out[] = $cls;
            }
        }
        $out = array_values(array_unique($out));
        if ($out === []) {
            throw new ValidationException(['privileges' => ['empty']]);
        }

        return implode(',', $out);
    }
}
