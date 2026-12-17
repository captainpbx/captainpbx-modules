<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\Modules\CaptainAi\Agent\AgentSessions;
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
        return [
            'catalog' => $this->vendors->catalog(),
            'vendors' => $this->vendors->listPublic(),
            'queue_depth' => $this->redis->queueDepth(),
            'supported' => $this->vendors->defaultRow() !== null,
        ];
    }

    /**
     * Every organization with its access, limits and what it used in one month. No single calls: those belong to the organization.
     *
     * @return array{month: string, months: list<string>, limits: array<string, int>, total: array<string, int>, rows: list<array<string, mixed>>}
     */
    public function usage(string $month = ''): array
    {
        $months = [];
        for ($i = 0; $i < 12; ++$i) {
            $months[] = gmdate('Ym', (int) gmmktime(0, 0, 0, (int) gmdate('n') - $i, 1, (int) gmdate('Y')));
        }
        $month = in_array($month, $months, true) ? $month : $months[0];
        $used = $this->usage->usedByTenant($month);
        $saved = [];
        foreach ($this->factory->system('captainai_tenant_entitlements')->all() as $row) {
            $saved[(string) $row['subject_tenant_id']] = $row;
        }
        $total = array_fill_keys(CaptainAiUsageService::FEATURES, 0);
        $rows = [];
        foreach ($this->factory->global('tenants_tenants')->all() as $t) {
            $id = (string) $t['id'];
            $mine = ($used[$id] ?? []) + array_fill_keys(CaptainAiUsageService::FEATURES, 0);
            foreach ($total as $feature => $n) {
                $total[$feature] = $n + $mine[$feature];
            }
            // A disabled organization is only listed when it used something.
            if (($t['status'] ?? '') === 'disabled' && array_sum($mine) === 0) {
                continue;
            }
            $row = $saved[$id] ?? null;
            $rows[] = [
                'tenant_id' => $id,
                'tenant_name' => (string) ($t['name'] ?? $id),
                'active' => ($t['status'] ?? '') !== 'disabled',
                'entitled' => !empty($row['entitled']),
                'limits' => array_map(static fn (string $column): int => (int) ($row[$column] ?? 0), CaptainAiUsageService::LIMITS),
                'hard_cap' => $row === null ? true : !empty($row['hard_cap']),
                'notes' => (string) ($row['notes'] ?? ''),
                'max_agent_calls' => (int) ($row['max_agent_calls'] ?? AgentSessions::MAX_PER_TENANT),
                'used' => $mine,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['tenant_name'], $b['tenant_name']));

        return ['month' => $month, 'months' => $months, 'limits' => $this->usage->platformMinutes(), 'total' => $total, 'rows' => $rows];
    }

    /** The same numbers for a spreadsheet, one line per organization. */
    public function usageCsv(string $month): string
    {
        $data = $this->usage($month);
        $lines = [['month', 'organization', 'transcription_minutes', 'transcription_limit', 'voice_agent_minutes', 'voice_agent_limit', 'speech_characters']];
        foreach ($data['rows'] as $r) {
            $min = static fn (string $feature): string => number_format($r['used'][$feature] / 60, 1, '.', '');
            $lines[] = [$data['month'], CaptainAiUsageService::cell($r['tenant_name']), $min('transcription'), (string) $r['limits']['transcription'], $min('voice_agent'), (string) $r['limits']['voice_agent'], (string) $r['used']['speech']];
        }

        return CaptainAiUsageService::lines($lines);
    }

    /** @param array<string, mixed> $payload what is left out stays as it is */
    public function saveEntitlement(string $tenantId, array $payload): void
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
        $data = ['subject_tenant_id' => $tenantId];
        foreach (['entitled', 'hard_cap'] as $flag) {
            if (isset($payload[$flag])) {
                $data[$flag] = !empty($payload[$flag]) ? 1 : 0;
            }
        }
        foreach (CaptainAiUsageService::LIMITS as $column) {
            if (!isset($payload[$column])) {
                continue;
            }
            if (!is_numeric($payload[$column]) || (int) $payload[$column] < 0) {
                throw new ConflictException('Use a number of minutes, or 0 for no limit');
            }
            $data[$column] = min(100000000, (int) $payload[$column]);
        }
        if (isset($payload['notes'])) {
            $data['notes'] = mb_substr(trim((string) $payload['notes']), 0, 255);
        }
        if (is_numeric($payload['max_agent_calls'] ?? null)) {
            $data['max_agent_calls'] = max(0, min(1000, (int) $payload['max_agent_calls']));
        }
        if ($existing === null) {
            $this->factory->system('captainai_tenant_entitlements')->insert([
                'id' => Ulid::generate(),
                'entitled' => 0,
                'hard_cap' => 1,
                'notes' => '',
                ...array_fill_keys(array_values(CaptainAiUsageService::LIMITS), 0),
                ...$data,
            ]);
        } else {
            $this->factory->system('captainai_tenant_entitlements')->update((string) $existing['id'], $data);
        }
        $this->policy->invalidateTenant($tenantId);
    }
}
