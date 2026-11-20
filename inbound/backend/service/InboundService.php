<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class InboundService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly DestinationRegistry $destinations,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('inbound.read');
        return $this->listIn($this->current->requireTenant());
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('inbound.read');
        return $this->publicRow($this->require($this->current->requireTenant(), $id), $this->current->requireTenant());
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('inbound.write');
        $ctx = $this->current->requireTenant();
        $id = $this->factory->tenant('inbound_routes', $ctx)->insert($this->normalize($payload, [], $ctx));
        $this->apply->markPending();
        return $this->publicRow($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('inbound.write');
        $ctx = $this->current->requireTenant();
        $row = $this->require($ctx, $id);
        $this->factory->tenant('inbound_routes', $ctx)->update($id, $this->normalize($payload, $row, $ctx));
        $this->apply->markPending();
        return $this->publicRow($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('inbound.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->factory->tenant('inbound_routes', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /** @return list<array{tenant_slug: string, context: TenantContext, routes: list<array<string, mixed>>}> */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = ['tenant_slug' => (string) $tenant['slug'], 'context' => $ctx, 'routes' => $this->listIn($ctx)];
        }
        return $out;
    }

    /**
     * Organizations that accept leftover INVITEs (no trunk/phone match).
     *
     * @return list<array{slug: string, sip_domain: string, exact_dids: list<string>}>
     */
    public function unidentifiedIngressTenants(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            if (empty($tenant['accept_unidentified_sip'])) {
                continue;
            }
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $exact = [];
            foreach ($this->listIn($ctx) as $route) {
                if (empty($route['enabled'])) {
                    continue;
                }
                $did = trim((string) ($route['did'] ?? ''));
                if ($did === '' || strpbrk($did, 'XNZ!.[]') !== false) {
                    continue;
                }
                $exact[] = $did;
            }
            $out[] = [
                'slug' => (string) $tenant['slug'],
                'sip_domain' => strtolower((string) ($tenant['sip_domain'] ?? '')),
                'exact_dids' => $exact,
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        $rows = $this->factory->tenant('inbound_routes', $ctx)->filter([], 'priority');
        usort($rows, static fn (array $a, array $b): int => [(int) !$a['cid_priority'], (int) $a['priority']] <=> [(int) !$b['cid_priority'], (int) $b['priority']]);
        return array_map(fn (array $r): array => $this->publicRow($r, $ctx), $rows);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $old @return array<string, mixed> */
    private function normalize(array $payload, array $old, TenantContext $ctx): array
    {
        $type = trim((string) ($payload['destination_type'] ?? $old['destination_type'] ?? ''));
        $id = trim((string) ($payload['destination_id'] ?? $old['destination_id'] ?? '')) ?: null;
        $arg = trim((string) ($payload['destination_arg'] ?? $old['destination_arg'] ?? '')) ?: null;
        try {
            $ref = new DestinationRef($type, $id, $arg);
        } catch (\InvalidArgumentException) {
            throw new ValidationException(['destination_type' => ['invalid']]);
        }
        if (!$this->destinations->exists($ctx, $ref)) {
            throw new ValidationException(['destination' => ['unknown_or_cross_tenant']]);
        }
        $did = trim((string) ($payload['did'] ?? $old['did'] ?? ''));
        $cid = trim((string) ($payload['cid'] ?? $old['cid'] ?? ''));
        if (($did !== '' && preg_match('/^[0-9+*#XNZ!.\\[\\]-]+$/i', $did) !== 1)
            || ($cid !== '' && preg_match('/^[0-9+*#XNZ!.\\[\\]-]+$/i', $cid) !== 1)) {
            throw new ValidationException(['did' => ['invalid_pattern']]);
        }
        $record = (string) ($payload['record'] ?? $old['record'] ?? 'inherit');
        return [
            'name' => trim((string) ($payload['name'] ?? $old['name'] ?? '')),
            'did' => $did, 'cid' => $cid,
            'cid_priority' => !empty($payload['cid_priority'] ?? $old['cid_priority'] ?? false) ? 1 : 0,
            'priority' => max(1, (int) ($payload['priority'] ?? $old['priority'] ?? 100)),
            'destination_type' => $type, 'destination_id' => $id, 'destination_arg' => $arg,
            'record' => in_array($record, ['inherit','yes','no','ondemand'], true) ? $record : 'inherit',
            'enabled' => array_key_exists('enabled', $payload) ? (!empty($payload['enabled']) ? 1 : 0) : (!empty($old['enabled'] ?? true) ? 1 : 0),
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['enabled'] = (bool) $row['enabled'];
        $row['cid_priority'] = (bool) $row['cid_priority'];
        $ref = new DestinationRef((string) $row['destination_type'], $row['destination_id'] ? (string) $row['destination_id'] : null, $row['destination_arg'] ? (string) $row['destination_arg'] : null);
        try {
            $row['destination_label'] = $this->destinations->labelFor($ctx, $ref);
        } catch (\Throwable) {
            $row['destination_label'] = 'Missing destination: ' . $ref->type;
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('inbound_routes', $ctx)->find($id) ?? throw new NotFoundException('Inbound route not found');
    }
    private function auth(string $permission): void { $this->authorizer->authorize($this->session->requireIdentity(), $permission); }
}
