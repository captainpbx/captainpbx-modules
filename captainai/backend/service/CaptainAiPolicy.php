<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/**
 * Platform entitlement + tenant masters + per-user on/off (default off).
 * Call recordings are gated by direction: inbound | outbound | internal | external.
 */
final class CaptainAiPolicy
{
    public const CALL_DIRECTIONS = ['inbound', 'outbound', 'internal', 'external'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiRedis $redis,
        private readonly CaptainAiOwnerResolver $owners,
    ) {
    }

    public function tenantEntitled(string $tenantId): bool
    {
        $cached = $this->redis->cacheGet('captainai:entitled:' . $tenantId);
        if ($cached !== null) {
            return $cached === '1';
        }
        $row = $this->entitlementRow($tenantId);
        $ok = $row !== null && !empty($row['entitled']);
        $this->redis->cacheSet('captainai:entitled:' . $tenantId, $ok ? '1' : '0', 45);

        return $ok;
    }

    /** @return array{entitled: bool, monthly_minute_cap: int, hard_cap: bool, notes: string}|null */
    public function entitlement(string $tenantId): ?array
    {
        $row = $this->entitlementRow($tenantId);
        if ($row === null) {
            return null;
        }

        return [
            'entitled' => !empty($row['entitled']),
            'monthly_minute_cap' => (int) ($row['monthly_minute_cap'] ?? 0),
            'hard_cap' => !empty($row['hard_cap']),
            'notes' => (string) ($row['notes'] ?? ''),
        ];
    }

    /**
     * @return array{
     *   call_inbound: bool,
     *   call_outbound: bool,
     *   call_internal: bool,
     *   call_external: bool,
     *   voicemail: bool,
     *   portal_transcripts: bool,
     *   language: string,
     *   diarize: bool,
     *   sentiment_enabled: bool
     * }
     */
    public function tenantSettings(string $tenantId): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('captainai_tenant_settings', $ctx)->all();
        $row = $rows[0] ?? null;
        $legacyAll = $row !== null && !empty($row['call_recordings']);
        $hasDirectionCols = $row !== null && array_key_exists('call_inbound', $row);

        return [
            'call_inbound' => $hasDirectionCols ? !empty($row['call_inbound']) : $legacyAll,
            'call_outbound' => $hasDirectionCols ? !empty($row['call_outbound']) : $legacyAll,
            'call_internal' => $hasDirectionCols ? !empty($row['call_internal']) : $legacyAll,
            'call_external' => $hasDirectionCols ? !empty($row['call_external']) : $legacyAll,
            'voicemail' => !empty($row['voicemail']),
            'portal_transcripts' => $row === null ? true : !empty($row['portal_transcripts']),
            'language' => (string) ($row['language'] ?? ''),
            'diarize' => true,
            'sentiment_enabled' => true,
        ];
    }

    /**
     * @param 'call'|'call_recording'|'voicemail'|string $kind
     */
    public function allows(string $tenantId, string $kind, ?string $ownerUserId, ?string $sourceId = null): bool
    {
        if (!$this->tenantEntitled($tenantId)) {
            return false;
        }
        if ($ownerUserId === null || $ownerUserId === '') {
            return false;
        }
        $settings = $this->tenantSettings($tenantId);
        $policy = $this->userPolicy($tenantId, $ownerUserId);

        if ($kind === 'voicemail') {
            return $settings['voicemail'] && $policy['voicemail'];
        }

        if (!in_array($kind, ['call', 'call_recording', 'recording'], true)) {
            return false;
        }

        $direction = $this->owners->directionForLinkedid($tenantId, (string) $sourceId);
        $bucket = $this->directionBucket($direction);
        $masterKey = 'call_' . $bucket;
        $userKey = 'call_' . $bucket;

        return !empty($settings[$masterKey]) && !empty($policy[$userKey]);
    }

    /**
     * @return array{
     *   call_inbound: bool,
     *   call_outbound: bool,
     *   call_internal: bool,
     *   call_external: bool,
     *   voicemail: bool
     * }
     */
    public function userPolicy(string $tenantId, string $userId): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        foreach ($this->factory->tenant('captainai_user_policies', $ctx)->all() as $row) {
            if ((string) ($row['user_id'] ?? '') !== $userId) {
                continue;
            }

            return $this->policyFromRow($row);
        }

        return self::defaultUserPolicy();
    }

    /**
     * All per-user policies for a tenant (one table scan). Missing users → default off.
     *
     * @return array<string, array{
     *   call_inbound: bool,
     *   call_outbound: bool,
     *   call_internal: bool,
     *   call_external: bool,
     *   voicemail: bool
     * }>
     */
    public function userPoliciesMap(string $tenantId): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $map = [];
        foreach ($this->factory->tenant('captainai_user_policies', $ctx)->all() as $row) {
            $uid = (string) ($row['user_id'] ?? '');
            if ($uid === '') {
                continue;
            }
            $map[$uid] = $this->policyFromRow($row);
        }

        return $map;
    }

    /**
     * @return array{
     *   call_inbound: bool,
     *   call_outbound: bool,
     *   call_internal: bool,
     *   call_external: bool,
     *   voicemail: bool
     * }
     */
    public static function defaultUserPolicy(): array
    {
        return [
            'call_inbound' => false,
            'call_outbound' => false,
            'call_internal' => false,
            'call_external' => false,
            'voicemail' => false,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *   call_inbound: bool,
     *   call_outbound: bool,
     *   call_internal: bool,
     *   call_external: bool,
     *   voicemail: bool
     * }
     */
    private function policyFromRow(array $row): array
    {
        if (array_key_exists('call_inbound', $row)) {
            return [
                'call_inbound' => !empty($row['call_inbound']),
                'call_outbound' => !empty($row['call_outbound']),
                'call_internal' => !empty($row['call_internal']),
                'call_external' => !empty($row['call_external']),
                'voicemail' => !empty($row['voicemail']),
            ];
        }
        // Legacy string flags → default off (inherit removed).
        $callsOn = strtolower((string) ($row['transcribe_calls'] ?? '')) === 'on';
        $vmOn = strtolower((string) ($row['transcribe_voicemail'] ?? '')) === 'on';

        return [
            'call_inbound' => $callsOn,
            'call_outbound' => $callsOn,
            'call_internal' => $callsOn,
            'call_external' => $callsOn,
            'voicemail' => $vmOn,
        ];
    }

    public function underCap(string $tenantId, int $estimateSeconds): bool
    {
        $ent = $this->entitlement($tenantId);
        if ($ent === null || !$ent['entitled']) {
            return false;
        }
        $capMin = $ent['monthly_minute_cap'];
        if ($capMin <= 0) {
            return true;
        }
        $period = gmdate('Ym');
        $snap = $this->redis->usageSnapshot($tenantId, $period);
        $used = max($snap['used'], $snap['reserved']);
        $capSec = $capMin * 60;

        return ($used + $estimateSeconds) <= $capSec;
    }

    public function invalidateTenant(string $tenantId): void
    {
        $this->redis->cacheDelete('captainai:entitled:' . $tenantId);
    }

    public function directionBucket(string $direction): string
    {
        $direction = strtolower(trim($direction));
        if (in_array($direction, ['inbound', 'outbound', 'internal'], true)) {
            return $direction;
        }

        return 'external';
    }

    /** @return array<string, mixed>|null */
    private function entitlementRow(string $tenantId): ?array
    {
        foreach ($this->factory->system('captainai_tenant_entitlements')->all() as $row) {
            if ((string) ($row['subject_tenant_id'] ?? '') === $tenantId) {
                return $row;
            }
        }

        return null;
    }
}
