<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\SystemClock;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class TrunkHistoryService
{
    public const SAMPLES_TABLE = 'endpointwatch_trunk_samples';
    public const HOURLY_TABLE = 'endpointwatch_trunk_hourly';
    public const REG_HISTORY_TABLE = 'endpointwatch_trunk_reg_history';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TrunkDirectory $trunks,
        private readonly TrunkUsageService $usage,
        private readonly TrunkConcurrencySweep $sweep,
        private readonly SystemClock $clock,
    ) {
    }

    /**
     * @param array{overall: array{current: int, inbound: int, outbound: int}, trunks: list<array<string, mixed>>} $live
     */
    public function persistSample(TenantContext $ctx, array $live): void
    {
        $overall = $live['overall'];
        $this->factory->tenant(self::SAMPLES_TABLE, $ctx)->insert([
            'sampled_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            'overall_current' => (int) $overall['current'],
            'overall_inbound' => (int) $overall['inbound'],
            'overall_outbound' => (int) $overall['outbound'],
            'payload_json' => json_encode($live['trunks'], JSON_THROW_ON_ERROR),
        ]);
        $this->prune($ctx, self::SAMPLES_TABLE, 'sampled_at');
    }

    /**
     * Insert REGISTER/UNREGISTER only when status changes. Returns latest row per trunk.
     *
     * @param list<array<string, mixed>> $catalog
     * @param array<string, array{status: string, server_uri?: string, client_uri?: string, endpoint?: string}> $outbound
     * @return array<string, array<string, mixed>>
     */
    public function recordRegistrationChanges(TenantContext $ctx, array $catalog, array $outbound): array
    {
        $last = $this->lastRegByTrunk($ctx);
        $table = $this->factory->tenant(self::REG_HISTORY_TABLE, $ctx);
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        foreach ($catalog as $trunk) {
            if (empty($trunk['sends_register'])) {
                continue;
            }
            $tid = (string) ($trunk['id'] ?? '');
            $regId = (string) ($trunk['registration'] ?? '');
            if ($tid === '' || $regId === '') {
                continue;
            }
            $live = $outbound[$regId] ?? ['status' => 'unregistered', 'server_uri' => ''];
            $status = $this->normalizeRegStatus((string) ($live['status'] ?? ''));
            if ($status === 'trying') {
                continue;
            }
            $event = match ($status) {
                'registered' => 'reg',
                'rejected' => 'reject',
                default => 'unreg',
            };
            $prev = $last[$tid] ?? null;
            $prevStatus = is_array($prev) ? (string) ($prev['status'] ?? '') : '';
            if ($prevStatus === $status) {
                continue;
            }
            $server = $this->clip((string) ($live['server_uri'] ?? ''), 255);
            $table->insert([
                'trunk_id' => $tid,
                'event' => $event,
                'status' => $status,
                'server_uri' => $server !== '' ? $server : null,
                'occurred_at' => $now,
            ]);
            $last[$tid] = [
                'trunk_id' => $tid,
                'event' => $event,
                'status' => $status,
                'server_uri' => $server,
                'occurred_at' => $now,
            ];
        }
        $this->prune($ctx, self::REG_HISTORY_TABLE, 'occurred_at');

        return $last;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function lastRegByTrunk(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->filter([], 'occurred_at', 'DESC', 250) as $row) {
            $tid = (string) ($row['trunk_id'] ?? '');
            if ($tid === '' || isset($out[$tid])) {
                continue;
            }
            $out[$tid] = $row;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function registrationEvents(TenantContext $ctx, string $trunkId, string $since, int $limit = 80): array
    {
        $out = [];
        foreach ($this->factory->tenant(self::REG_HISTORY_TABLE, $ctx)->filter(
            [['trunk_id', '=', $trunkId], ['occurred_at', '>=', $since]],
            'occurred_at',
            'DESC',
            $limit,
        ) as $row) {
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'event' => (string) ($row['event'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'server_uri' => (string) ($row['server_uri'] ?? ''),
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
            ];
        }

        return $out;
    }

    public function normalizeRegStatus(string $raw): string
    {
        $s = strtolower(trim($raw));
        if ($s === '') {
            return 'unregistered';
        }
        if (str_contains($s, 'reject') || str_contains($s, 'forbidden') || str_contains($s, 'auth')) {
            return 'rejected';
        }
        if (str_contains($s, 'unreg')) {
            return 'unregistered';
        }
        if (str_contains($s, 'registered')) {
            return 'registered';
        }
        if (str_contains($s, 'trying') || str_contains($s, 'sent') || str_contains($s, 'request')) {
            return 'trying';
        }

        return 'unregistered';
    }

    private function clip(string $value, int $max): string
    {
        return strlen($value) <= $max ? $value : substr($value, 0, $max);
    }

    /**
     * @return list<array{sampled_at: string, current: int, inbound: int, outbound: int}>
     */
    public function overallSeries(string $range, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $hours = $this->rangeHours($range);
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $points = [];
        foreach ($this->factory->tenant(self::SAMPLES_TABLE, $ctx)->filter([['sampled_at', '>=', $since]], 'sampled_at', 'ASC') as $row) {
            $points[] = [
                'sampled_at' => (string) ($row['sampled_at'] ?? ''),
                'current' => (int) ($row['overall_current'] ?? 0),
                'inbound' => (int) ($row['overall_inbound'] ?? 0),
                'outbound' => (int) ($row['overall_outbound'] ?? 0),
            ];
        }
        if ($range !== '24h') {
            return $this->downsampleMax($points, $range === '7d' ? 3600 : 7200);
        }

        return $points;
    }

    /**
     * @return array<string, mixed>
     */
    public function live(?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();

        return $this->usage->liveForTenant($ctx);
    }

    /**
     * Last persisted trunk sample for this tenant. No AMI.
     *
     * @return array{overall: array{current: int, inbound: int, outbound: int}, trunks: list<array<string, mixed>>}
     */
    public function lastLive(TenantContext $ctx): array
    {
        $rows = $this->factory->tenant(self::SAMPLES_TABLE, $ctx)->filter([], 'sampled_at', 'DESC', 1);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return ['overall' => ['current' => 0, 'inbound' => 0, 'outbound' => 0], 'trunks' => []];
        }

        return [
            'overall' => [
                'current' => (int) ($row['overall_current'] ?? 0),
                'inbound' => (int) ($row['overall_inbound'] ?? 0),
                'outbound' => (int) ($row['overall_outbound'] ?? 0),
            ],
            'trunks' => $this->decodeList($row['payload_json'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function trunkDetail(string $trunkId, string $range, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $meta = $this->requireTrunk($ctx, $trunkId);
        $live = $this->usage->liveForTenant($ctx);
        $liveRow = null;
        foreach ($live['trunks'] as $row) {
            if ((string) $row['id'] === $trunkId) {
                $liveRow = $row;
                break;
            }
        }
        $hours = $this->rangeHours($range);
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $points = [];
        foreach ($this->factory->tenant(self::SAMPLES_TABLE, $ctx)->filter([['sampled_at', '>=', $since]], 'sampled_at', 'ASC') as $row) {
            $at = (string) ($row['sampled_at'] ?? '');
            $payload = $this->decodeList($row['payload_json'] ?? null);
            $found = ['current' => 0, 'inbound' => 0, 'outbound' => 0];
            foreach ($payload as $item) {
                if ((string) ($item['id'] ?? '') === $trunkId) {
                    $found = [
                        'current' => (int) ($item['current'] ?? 0),
                        'inbound' => (int) ($item['inbound'] ?? 0),
                        'outbound' => (int) ($item['outbound'] ?? 0),
                    ];
                    break;
                }
            }
            $points[] = ['sampled_at' => $at] + $found;
        }
        usort($points, static fn (array $a, array $b): int => strcmp($a['sampled_at'], $b['sampled_at']));
        if ($range !== '24h') {
            $points = $this->downsampleMax($points, $range === '7d' ? 3600 : 7200);
        }
        $peak = $this->peakFor($ctx, $trunkId, $since);
        $lastReg = $this->lastRegByTrunk($ctx)[$trunkId] ?? null;

        return [
            'trunk' => $meta,
            'live' => $liveRow,
            'range' => in_array($range, ['24h', '7d', '30d'], true) ? $range : '24h',
            'history' => $points,
            'peak' => $peak,
            'pattern' => $this->patternFor($ctx, $trunkId, $range),
            'registration' => [
                'sends' => !empty($meta['sends_register']),
                'status' => is_array($lastReg) ? (string) ($lastReg['status'] ?? '') : null,
                'updated_at' => is_array($lastReg) ? (string) ($lastReg['occurred_at'] ?? '') : null,
                'events' => !empty($meta['sends_register']) ? $this->registrationEvents($ctx, $trunkId, $since) : [],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function peak(string $trunkId, string $range, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $this->requireTrunk($ctx, $trunkId);
        $hours = $this->rangeHours($range);
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');

        return $this->peakFor($ctx, $trunkId, $since);
    }

    /**
     * @return array<string, mixed>
     */
    public function pattern(string $trunkId, string $range, ?TenantContext $ctx = null): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'endpointwatch.read');
        $ctx ??= $this->current->requireTenant();
        $this->requireTrunk($ctx, $trunkId);

        return $this->patternFor($ctx, $trunkId, $range);
    }

    public function rollupClosedHour(?TenantContext $only = null): int
    {
        $hourStart = $this->clock->now()->modify('-1 hour')->setTime(
            (int) $this->clock->now()->modify('-1 hour')->format('H'),
            0,
            0,
        );
        $from = $hourStart->format('Y-m-d H:i:s');
        $to = $hourStart->modify('+1 hour')->format('Y-m-d H:i:s');
        $written = 0;
        $tenants = $only !== null ? [['id' => $only->tenantId()]] : null;
        if ($tenants === null) {
            return 0;
        }
        $this->writeHour($only, $from, $to);
        ++$written;

        return $written;
    }

    public function rollupHourForTenant(TenantContext $ctx, \DateTimeImmutable $hourStart): void
    {
        $from = $hourStart->format('Y-m-d H:i:s');
        $to = $hourStart->modify('+1 hour')->format('Y-m-d H:i:s');
        $this->writeHour($ctx, $from, $to);
    }

    private function writeHour(TenantContext $ctx, string $from, string $to): void
    {
        $rows = $this->answeredCdrs($ctx, $from, $to);
        $walkRows = [];
        $answered = ['__all' => 0];
        $inbound = ['__all' => 0];
        $outbound = ['__all' => 0];
        $talk = ['__all' => 0];
        foreach ($rows as $row) {
            $tid = (string) ($row['trunk_id'] ?? '');
            if ($tid === '') {
                continue;
            }
            $start = strtotime((string) $row['start_at']) ?: 0;
            $bill = max(0, (int) ($row['billsec'] ?? 0));
            $end = $start + $bill;
            $walkRows[] = ['start_ts' => $start, 'end_ts' => $end, 'trunk_id' => $tid];
            $dir = strtolower((string) ($row['direction'] ?? ''));
            $answered[$tid] = ($answered[$tid] ?? 0) + 1;
            $answered['__all']++;
            $talk[$tid] = ($talk[$tid] ?? 0) + $bill;
            $talk['__all'] += $bill;
            if ($dir === 'inbound') {
                $inbound[$tid] = ($inbound[$tid] ?? 0) + 1;
                $inbound['__all']++;
            } else {
                $outbound[$tid] = ($outbound[$tid] ?? 0) + 1;
                $outbound['__all']++;
            }
        }
        $result = $this->sweep->walk($walkRows);
        $table = $this->factory->tenant(self::HOURLY_TABLE, $ctx);
        foreach ($table->all() as $existing) {
            if ((string) ($existing['hour_at'] ?? '') === $from) {
                $table->delete((string) $existing['id']);
            }
        }
        $ids = array_unique(array_filter(array_map(
            static fn (array $r): string => (string) ($r['trunk_id'] ?? ''),
            $rows,
        )));
        $this->insertHourly($table, $from, null, $result['overall_peak'], $answered['__all'], $inbound['__all'], $outbound['__all'], $talk['__all']);
        foreach ($ids as $tid) {
            $this->insertHourly(
                $table,
                $from,
                $tid,
                (int) ($result['per_trunk'][$tid] ?? 0),
                (int) ($answered[$tid] ?? 0),
                (int) ($inbound[$tid] ?? 0),
                (int) ($outbound[$tid] ?? 0),
                (int) ($talk[$tid] ?? 0),
            );
        }
    }

    /**
     * @param \CaptainPbx\CaptainCore\Database\Repository\Records $table
     */
    private function insertHourly(object $table, string $hour, ?string $trunkId, int $peak, int $answered, int $in, int $out, int $talk): void
    {
        $table->insert([
            'hour_at' => $hour,
            'trunk_id' => $trunkId,
            'peak' => $peak,
            'answered' => $answered,
            'inbound' => $in,
            'outbound' => $out,
            'talk_seconds' => $talk,
        ]);
    }

    /**
     * @return array{peak: int, at: string|null, calls: list<array<string, mixed>>}
     */
    private function peakFor(TenantContext $ctx, string $trunkId, string $since): array
    {
        $rows = $this->answeredCdrs($ctx, $since, null, $trunkId);
        $walk = [];
        foreach ($rows as $row) {
            $start = strtotime((string) $row['start_at']) ?: 0;
            $bill = max(0, (int) ($row['billsec'] ?? 0));
            $walk[] = ['start_ts' => $start, 'end_ts' => $start + $bill, 'trunk_id' => $trunkId];
        }
        $result = $this->sweep->walk($walk);
        $at = $result['overall_peak_at'];
        $calls = [];
        if ($at !== null) {
            foreach ($rows as $row) {
                $start = strtotime((string) $row['start_at']) ?: 0;
                $end = $start + max(0, (int) ($row['billsec'] ?? 0));
                if ($start <= $at && $end >= $at) {
                    $calls[] = [
                        'linkedid' => (string) ($row['linkedid'] ?? ''),
                        'source' => (string) ($row['source'] ?? ''),
                        'destination' => (string) ($row['destination'] ?? ''),
                        'start_at' => (string) ($row['start_at'] ?? ''),
                        'billsec' => (int) ($row['billsec'] ?? 0),
                        'direction' => (string) ($row['direction'] ?? ''),
                    ];
                }
            }
        }

        return [
            'peak' => $result['overall_peak'],
            'at' => $at !== null ? date('Y-m-d H:i:s', $at) : null,
            'calls' => $calls,
        ];
    }

    /**
     * @return array{hours: list<array{hour: int, average: float}>, weekdays: list<array{weekday: int, average: float}>}
     */
    private function patternFor(TenantContext $ctx, string $trunkId, string $range): array
    {
        $hours = $this->rangeHours($range);
        $since = $this->clock->now()->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $byHour = array_fill(0, 24, ['sum' => 0, 'n' => 0]);
        $byDow = array_fill(0, 7, ['sum' => 0, 'n' => 0]);
        foreach ($this->factory->tenant(self::HOURLY_TABLE, $ctx)->filter([
            ['hour_at', '>=', $since],
            ['trunk_id', '=', $trunkId],
        ], 'hour_at', 'ASC') as $row) {
            $at = (string) ($row['hour_at'] ?? '');
            $ts = strtotime($at) ?: 0;
            $h = (int) date('G', $ts);
            $d = (int) date('w', $ts);
            $peak = (int) ($row['peak'] ?? 0);
            $byHour[$h]['sum'] += $peak;
            $byHour[$h]['n']++;
            $byDow[$d]['sum'] += $peak;
            $byDow[$d]['n']++;
        }
        $hourOut = [];
        foreach ($byHour as $h => $agg) {
            $hourOut[] = ['hour' => $h, 'average' => $agg['n'] > 0 ? round($agg['sum'] / $agg['n'], 1) : 0.0];
        }
        $dowOut = [];
        foreach ($byDow as $d => $agg) {
            $dowOut[] = ['weekday' => $d, 'average' => $agg['n'] > 0 ? round($agg['sum'] / $agg['n'], 1) : 0.0];
        }

        return ['hours' => $hourOut, 'weekdays' => $dowOut];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function answeredCdrs(TenantContext $ctx, string $from, ?string $to, ?string $trunkId = null): array
    {
        $preds = [
            ['start_at', '>=', $from],
            ['disposition', '=', 'ANSWERED'],
        ];
        if ($to !== null) {
            $preds[] = ['start_at', '<', $to];
        }
        if ($trunkId !== null) {
            $preds[] = ['trunk_id', '=', $trunkId];
        }
        $out = [];
        foreach ($this->factory->tenant('cdr_records', $ctx)->filter($preds, 'start_at', 'ASC') as $row) {
            if ((int) ($row['billsec'] ?? 0) <= 0) {
                continue;
            }
            if ($trunkId === null && (string) ($row['trunk_id'] ?? '') === '') {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /** @return array{id: string, name: string, endpoint: string, sends_register: bool, registration: string} */
    private function requireTrunk(TenantContext $ctx, string $trunkId): array
    {
        foreach ($this->trunks->listForTenant($ctx) as $row) {
            if ((string) $row['id'] === $trunkId) {
                return [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'endpoint' => (string) $row['endpoint'],
                    'sends_register' => !empty($row['sends_register']),
                    'registration' => (string) ($row['registration'] ?? ''),
                ];
            }
        }

        throw new NotFoundException('Trunk not found');
    }

    private function rangeHours(string $range): int
    {
        return match ($range) {
            '7d' => 24 * 7,
            '30d' => 24 * 30,
            default => 24,
        };
    }

    /**
     * @param list<array{sampled_at: string, current: int, inbound: int, outbound: int}> $points
     * @return list<array{sampled_at: string, current: int, inbound: int, outbound: int}>
     */
    private function downsampleMax(array $points, int $bucketSeconds): array
    {
        $buckets = [];
        foreach ($points as $pt) {
            $ts = strtotime($pt['sampled_at']) ?: 0;
            $key = (string) (intdiv($ts, $bucketSeconds) * $bucketSeconds);
            if (!isset($buckets[$key]) || $pt['current'] > $buckets[$key]['current']) {
                $buckets[$key] = $pt;
            }
        }
        ksort($buckets);

        return array_values($buckets);
    }

    /** @return list<array<string, mixed>> */
    private function decodeList(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function prune(TenantContext $ctx, string $table, string $column): void
    {
        $cutoff = $this->clock->now()->modify('-35 days')->format('Y-m-d H:i:s');
        $records = $this->factory->tenant($table, $ctx);
        foreach ($records->all() as $row) {
            if ((string) ($row[$column] ?? '') < $cutoff) {
                $records->delete((string) $row['id']);
            }
        }
    }
}
