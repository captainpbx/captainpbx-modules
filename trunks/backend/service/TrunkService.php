<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Service;

use CaptainPbx\Modules\Trunks\Repository\TrunkStore;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;
use CaptainPbx\CaptainCore\Telephony\TrunkLinkCleanup;

final class TrunkService implements TrunkDirectory
{
    public function __construct(
        private readonly TrunkStore $store,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly SecretBox $secrets,
        private readonly ApplyState $apply,
        private readonly TransactionManager $tx,
        private readonly TrunkLinkCleanup $trunkLinkCleanup,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->authorize('trunks.read');
        return array_map(fn (array $r): array => $this->publicRow($r), $this->store->records($this->current->requireTenant())->all());
    }

    /** @return array<string, mixed> */
    public function get(string $id, bool $reveal = false): array
    {
        $this->authorize($reveal ? 'trunks.write' : 'trunks.read');
        $row = $this->store->require($this->current->requireTenant(), $id);
        $out = $this->publicRow($row);
        if ($reveal) {
            $out['secret'] = $this->decrypt((string) ($row['secret_enc'] ?? ''));
        }
        return $out;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->authorize('trunks.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalize($payload, []);
        $id = $this->store->records($ctx)->insert($fields);
        $this->apply->markPending();
        return $this->publicRow($this->store->require($ctx, $id));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->authorize('trunks.write');
        $ctx = $this->current->requireTenant();
        $row = $this->store->require($ctx, $id);
        $this->store->records($ctx)->update($id, $this->normalize($payload, $row));
        $this->apply->markPending();
        return $this->publicRow($this->store->require($ctx, $id));
    }

    public function delete(string $id): void
    {
        $this->authorize('trunks.write');
        $ctx = $this->current->requireTenant();
        $this->store->require($ctx, $id);
        $this->tx->run(function () use ($ctx, $id): void {
            $this->trunkLinkCleanup->detachTrunk($ctx, $id);
            $this->store->records($ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @return array{secret: string} */
    public function setSecret(string $id, string $plain): array
    {
        $this->authorize('trunks.write');
        if (strlen($plain) < 8 || strlen($plain) > 128 || preg_match('/[\x00-\x1F]/', $plain)) {
            throw new ValidationException(['secret' => ['length_or_format']]);
        }
        $ctx = $this->current->requireTenant();
        $this->store->require($ctx, $id);
        $this->store->records($ctx)->update($id, ['secret_enc' => $this->secrets->encrypt($plain), 'apply_state' => 'pending']);
        $this->apply->markPending();
        return ['secret' => $plain];
    }

    /** @return array{secret: string} */
    public function rotateSecret(string $id): array
    {
        return $this->setSecret($id, bin2hex(random_bytes(16)));
    }

    public function listForTenant(TenantContext $context): array
    {
        $out = [];
        $slug = $this->tenants->slug($context->tenantId()) ?? '';
        foreach ($this->store->records($context)->all() as $row) {
            $id = (string) $row['id'];
            $mode = (string) ($row['auth_mode'] ?? '');
            $receives = (string) ($row['registration'] ?? '') === 'receive';
            $sendsRegister = (string) ($row['registration'] ?? '') === 'send'
                || (!$receives && in_array($mode, ['outbound', 'both'], true));
            $out[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'endpoint' => EndpointName::trunk($slug, $id),
                'registration' => $sendsRegister ? EndpointName::trunkRegistration($slug, $id) : '',
                'sends_register' => $sendsRegister,
                'direction' => (string) $row['direction'],
                'enabled' => $this->bool($row['enabled']),
                'outbound_cid' => (string) $row['outbound_cid'],
                'max_channels' => max(0, (int) ($row['max_channels'] ?? 0)),
            ];
        }
        return $out;
    }

    public function endpointName(string $trunkId, TenantContext $context): string
    {
        $this->assertUsable($trunkId, $context);
        return EndpointName::trunk($this->tenants->slug($context->tenantId()) ?? '', $trunkId);
    }

    /**
     * A route may list a trunk that is switched off; calls skip it until it is switched on again.
     */
    public function assertRoutable(string $trunkId, TenantContext $context): void
    {
        $row = $this->store->require($context, $trunkId);
        if (!in_array((string) $row['direction'], ['both', 'outbound'], true)) {
            throw new ValidationException(['trunk_ids' => ['unavailable']]);
        }
    }

    public function assertUsable(string $trunkId, TenantContext $context): void
    {
        $row = $this->store->require($context, $trunkId);
        if (!$this->bool($row['enabled']) || !in_array((string) $row['direction'], ['both', 'outbound'], true)) {
            throw new ValidationException(['trunk_ids' => ['unavailable']]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function compileRows(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->store->records($ctx)->all() as $row) {
                if (!$this->bool($row['enabled'])) {
                    continue;
                }
                $enc = (string) ($row['secret_enc'] ?? '');
                try {
                    $secret = $this->decrypt($enc);
                } catch (\Throwable) {
                    // Do not abort Sync & Apply for the whole appliance - still emit the endpoint.
                    $secret = '';
                }
                $row['tenant_slug'] = (string) $tenant['slug'];
                $row['secret'] = $secret;
                $row['match_hosts'] = $this->jsonList($row['match_hosts'] ?? '[]');
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $old @return array<string, mixed> */
    private function normalize(array $payload, array $old): array
    {
        $get = static fn (string $key, mixed $default = ''): mixed => $payload[$key] ?? $old[$key] ?? $default;
        $name = trim((string) $get('name'));
        $host = trim((string) $get('host'));
        $authMode = (string) $get('auth_mode', 'outbound');
        $match = $this->jsonList($get('match_hosts', []));
        $receiving = strtolower(trim((string) $get('registration'))) === 'receive';
        if ($name === '' || ($host === '' && !$receiving)) {
            throw new ValidationException(['name' => $name === '' ? ['required'] : [], 'host' => $host === '' ? ['required'] : []]);
        }
        if ($authMode === 'none' && $match === []) {
            throw new ValidationException(['match_hosts' => ['required_for_ip_auth']]);
        }
        foreach ($match as $candidate) {
            if (!preg_match('/^[A-Za-z0-9.:[\]\/_-]+$/', $candidate)) {
                throw new ValidationException(['match_hosts' => ['format']]);
            }
        }
        $enum = static function (mixed $value, array $allowed, string $fallback): string {
            $value = strtolower(trim((string) $value));
            return in_array($value, $allowed, true) ? $value : $fallback;
        };
        $username = trim((string) $get('username'));
        $plain = trim((string) ($payload['secret'] ?? ''));
        $needsAuth = $authMode !== 'none';
        if ($needsAuth && $username === '') {
            throw new ValidationException(['username' => ['required']]);
        }
        if ($needsAuth && $plain === '' && (string) ($old['secret_enc'] ?? '') === '') {
            throw new ValidationException(['secret' => ['required']]);
        }
        $regDefault = in_array($authMode, ['outbound', 'both'], true) ? 'send' : 'none';
        $identifyDefault = $needsAuth ? 'username' : 'ip';
        $registration = $enum($get('registration', $regDefault), ['none', 'send', 'receive'], $regDefault);
        $authModeNorm = $enum($authMode, ['none', 'outbound', 'inbound', 'both'], 'outbound');
        // Receive: the provider (or a gateway) registers to us with the trunk's username and password, so it must
        // authenticate inbound and we never send our own REGISTER.
        if ($registration === 'receive') {
            if (!$needsAuth) {
                throw new ValidationException(['registration' => ['receive_needs_credentials']]);
            }
            if ($authModeNorm === 'outbound') {
                $authModeNorm = 'both';
            }
        }
        $sendsRegister = $registration === 'send'
            || ($registration !== 'receive' && $needsAuth && in_array($authModeNorm, ['outbound', 'both'], true));
        return [
            'name' => $name, 'role' => 'tenant',
            'direction' => $enum($get('direction', 'both'), ['both', 'inbound', 'outbound'], 'both'),
            'enabled' => $this->bool($get('enabled', true)) ? 1 : 0, 'tech' => 'pjsip',
            'notes' => trim((string) $get('notes')), 'host' => $host,
            'port' => max(1, min(65535, (int) $get('port', 5060))),
            'transport' => $enum($get('transport', 'udp'), ['udp', 'tcp', 'tls'], 'udp'),
            'outbound_proxy' => $this->outboundProxy($get('outbound_proxy')),
            'outbound_proxy_hide' => $this->bool($get('outbound_proxy_hide')) ? 1 : 0,
            'auth_mode' => $authModeNorm,
            'username' => $username, 'auth_username' => trim((string) $get('auth_username', $username)) ?: $username,
            'secret_enc' => $plain !== '' ? $this->secrets->encrypt($plain) : (string) $get('secret_enc'),
            'realm' => trim((string) $get('realm')),
            'registration' => $registration,
            'contact_user' => trim((string) $get('contact_user')), 'client_uri_user' => trim((string) $get('client_uri_user')),
            'server_uri' => trim((string) $get('server_uri')), 'expiration' => max(60, (int) $get('expiration', 3600)),
            'retry_interval' => max(5, (int) $get('retry_interval', 60)), 'max_retries' => max(0, (int) $get('max_retries', 10)),
            'auth_rejection_permanent' => $this->bool($get('auth_rejection_permanent')) ? 1 : 0,
            'line' => ($sendsRegister || $this->bool($get('line'))) ? 1 : 0, 'support_path' => $this->bool($get('support_path')) ? 1 : 0,
            'from_user' => trim((string) $get('from_user')), 'from_domain' => trim((string) $get('from_domain')),
            'outbound_cid' => trim((string) $get('outbound_cid')),
            'send_rpid' => $this->bool($get('send_rpid', true)) ? 1 : 0, 'send_pai' => $this->bool($get('send_pai', true)) ? 1 : 0,
            'trust_id_inbound' => $this->bool($get('trust_id_inbound', true)) ? 1 : 0,
            'trust_id_outbound' => $this->bool($get('trust_id_outbound')) ? 1 : 0,
            'send_connected_line' => $this->bool($get('send_connected_line', true)) ? 1 : 0,
            'callerid_as_received' => $this->bool($get('callerid_as_received')) ? 1 : 0,
            'codecs' => trim((string) $get('codecs', 'ulaw,alaw')), 'dtmf_mode' => $enum($get('dtmf_mode', 'rfc4733'), ['rfc4733', 'inband', 'info', 'auto'], 'rfc4733'),
            'direct_media' => $this->bool($get('direct_media')) ? 1 : 0, 'force_rport' => $this->bool($get('force_rport', true)) ? 1 : 0,
            'rewrite_contact' => $this->bool($get('rewrite_contact', true)) ? 1 : 0, 'rtp_symmetric' => $this->bool($get('rtp_symmetric', true)) ? 1 : 0,
            'media_encryption' => $enum($get('media_encryption', 'no'), ['no', 'sdes'], 'no'),
            'media_encryption_optimistic' => $this->bool($get('media_encryption_optimistic')) ? 1 : 0,
            'max_channels' => max(0, (int) $get('max_channels')), 't38_udptl' => $this->bool($get('t38_udptl')) ? 1 : 0,
            'fax_detect' => $this->bool($get('fax_detect')) ? 1 : 0, 'match_hosts' => json_encode($match, JSON_THROW_ON_ERROR),
            'match_header' => trim((string) $get('match_header')),
            'identify_by' => $enum($get('identify_by', $identifyDefault), ['ip', 'username', 'auth_username', 'header'], $identifyDefault),
            'did_style' => $enum($get('did_style', 'as_received'), ['as_received', 'e164', 'national'], 'as_received'),
            'qualify_frequency' => max(0, (int) $get('qualify_frequency', 60)),
            'qualify_timeout_ms' => max(100, (int) $get('qualify_timeout_ms', 3000)), 'apply_state' => 'pending',
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row): array
    {
        unset($row['tenant_id'], $row['secret_enc']);
        $row['match_hosts'] = $this->jsonList($row['match_hosts'] ?? '[]');
        foreach (['enabled','outbound_proxy_hide','auth_rejection_permanent','line','support_path','send_rpid','send_pai','trust_id_inbound','trust_id_outbound','send_connected_line','callerid_as_received','direct_media','force_rport','rewrite_contact','rtp_symmetric','media_encryption_optimistic','t38_udptl','fax_detect'] as $key) {
            $row[$key] = $this->bool($row[$key] ?? false);
        }
        $row['secret'] = null;
        return $row;
    }

    /** @return list<string> */
    private function jsonList(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true) ?: [];
        }
        return array_values(array_filter(array_map('trim', is_array($value) ? $value : []), static fn (string $v): bool => $v !== ''));
    }

    private function outboundProxy(mixed $value): string
    {
        $value = str_replace(["\r", "\n", "\0"], '', trim((string) $value));
        if ($value === '') {
            return '';
        }
        if (!preg_match('/^sips?:/i', $value)) {
            $value = 'sip:' . $value;
        }
        if (preg_match('/^sips?:(?:\[[0-9a-fA-F:.]+\]|[A-Za-z0-9][A-Za-z0-9.-]*|\d{1,3}(?:\.\d{1,3}){3})(?::\d{1,5})?(?:;[A-Za-z0-9._=-]+)*$/i', $value) !== 1) {
            throw new ValidationException(['outbound_proxy' => ['format']]);
        }

        return $value;
    }

    private function decrypt(string $value): string { return $value === '' ? '' : $this->secrets->decrypt($value); }
    private function bool(mixed $value): bool { return is_bool($value) ? $value : in_array(strtolower((string) $value), ['1','true','yes','on'], true); }
    private function authorize(string $permission): void { $this->authorizer->authorize($this->session->requireIdentity(), $permission); }
}
