<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use RuntimeException;

final class CaptainAiPlatformService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiPolicy $policy,
        private readonly CaptainAiRedis $redis,
        private readonly CaptainAiUsageService $usage,
    ) {
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $entitled = 0;
        foreach ($this->factory->system('captainai_tenant_entitlements')->all() as $row) {
            if (!empty($row['entitled'])) {
                $entitled++;
            }
        }

        return [
            'catalog' => $this->vendors->catalog(),
            'vendors' => $this->vendors->listPublic(),
            'entitled_tenants' => $entitled,
            'queue_depth' => $this->redis->queueDepth(),
            'supported' => $this->vendors->defaultRow() !== null,
            'platform_cap' => $this->usage->platformUsage(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listEntitlements(): array
    {
        $used = $this->usage->usedByTenant();
        $byTenant = [];
        foreach ($this->factory->system('captainai_tenant_entitlements')->all() as $row) {
            $byTenant[(string) $row['subject_tenant_id']] = $row;
        }
        $out = [];
        foreach ($this->factory->global('tenants_tenants')->all() as $t) {
            if (($t['status'] ?? '') === 'disabled') {
                continue;
            }
            $tid = (string) $t['id'];
            $row = $byTenant[$tid] ?? null;
            $out[] = [
                'tenant_id' => $tid,
                'tenant_name' => (string) ($t['name'] ?? $tid),
                'entitled' => !empty($row['entitled']),
                'monthly_minute_cap' => (int) ($row['monthly_minute_cap'] ?? 0),
                'hard_cap' => $row === null ? true : !empty($row['hard_cap']),
                'notes' => (string) ($row['notes'] ?? ''),
                'usage_seconds' => $used[$tid] ?? 0,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['tenant_name'], $b['tenant_name']));

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveEntitlement(string $tenantId, array $payload): array
    {
        if ($this->factory->global('tenants_tenants')->find($tenantId) === null) {
            throw new RuntimeException('Unknown tenant');
        }
        $existing = null;
        foreach ($this->factory->system('captainai_tenant_entitlements')->all() as $row) {
            if ((string) ($row['subject_tenant_id'] ?? '') === $tenantId) {
                $existing = $row;
                break;
            }
        }
        $data = [
            'subject_tenant_id' => $tenantId,
            'entitled' => !empty($payload['entitled']) ? 1 : 0,
            'monthly_minute_cap' => max(0, (int) ($payload['monthly_minute_cap'] ?? 0)),
            'hard_cap' => !isset($payload['hard_cap']) || !empty($payload['hard_cap']) ? 1 : 0,
            'notes' => trim((string) ($payload['notes'] ?? '')),
        ];
        if ($existing === null) {
            $this->factory->system('captainai_tenant_entitlements')->insert([
                'id' => Ulid::generate(),
                ...$data,
            ]);
        } else {
            $this->factory->system('captainai_tenant_entitlements')->update((string) $existing['id'], $data);
        }
        $this->policy->invalidateTenant($tenantId);

        return $this->listEntitlements();
    }
}
