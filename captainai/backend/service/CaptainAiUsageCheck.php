<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\Modules\CaptainAi\Transcription\ElevenLabsDriver;

/** Once a day, compares yesterday's records (UTC) with what the vendor counted. It changes no record. */
final class CaptainAiUsageCheck
{
    private const TABLE = 'captainai_usage_checks';

    /** Vendors need some hours to finish counting a day. */
    private const FROM_HOUR = 6;

    private const RETRY = 3600;

    /** Differences up to this are normal: rounding and calls around midnight. */
    private const ALLOWED = ['transcription' => 120, 'speech' => 2000, 'voice_agent' => 120];

    public function __construct(
        private readonly Connection $db,
        private readonly RecordsFactory $factory,
        private readonly CaptainAiVendorService $vendors,
        private readonly UsageReportClient $client,
        private readonly NotificationCenter $notifications,
    ) {
    }

    public function run(?int $now = null): void
    {
        $now ??= time();
        if ((int) gmdate('G', $now) < self::FROM_HOUR) {
            return;
        }
        $day = gmdate('Y-m-d', $now - 86400);
        foreach ($this->vendors->checkable() as $v) {
            $old = $this->db->select('SELECT status, checked_at FROM ' . self::TABLE . ' WHERE driver = ? AND day = ?', [$v['driver'], $day]);
            $retry = $old !== [] && $old[0]['status'] === 'error' && strtotime($old[0]['checked_at'] . ' UTC') <= $now - self::RETRY;
            if ($old !== [] && !$retry) {
                continue;
            }
            $this->check($v['driver'], $v['api_key'], $day, $now);
        }
    }

    /** Asks the vendor if a saved key works. Read only. */
    public function testKey(string $vendorId): string
    {
        $key = $this->vendors->keyOf($vendorId);
        if ($key === '') {
            return 'no_access';
        }

        return match ($this->vendors->driverOf($vendorId)) {
            'elevenlabs' => (new ElevenLabsDriver($key))->checkKey(),
            default => $this->client->check($key),
        };
    }

    /** @return list<array<string, mixed>> newest first */
    public function recent(): array
    {
        return array_map(static fn (array $r): array => [
            'driver' => (string) $r['driver'],
            'day' => (string) $r['day'],
            'feature' => (string) $r['feature'],
            'ours' => (int) $r['ours'],
            'theirs' => (int) $r['theirs'],
            'status' => (string) $r['status'],
        ], $this->db->select('SELECT * FROM ' . self::TABLE . ' ORDER BY day DESC, driver, feature LIMIT 21'));
    }

    private function check(string $driver, string $key, string $day, int $now): void
    {
        $report = $this->client->day($key, $day);
        $ours = [];
        foreach ($this->db->select(
            "SELECT feature, SUM(quantity) AS q FROM captainai_usage_records WHERE vendor = ? AND key_owner = 'platform' AND result <> 'capped' AND occurred_at >= ? AND occurred_at < ? GROUP BY feature",
            [$driver, $day . ' 00:00:00', gmdate('Y-m-d', strtotime($day . ' UTC') + 86400) . ' 00:00:00'],
        ) as $r) {
            $ours[(string) $r['feature']] = (int) $r['q'];
        }
        $different = false;
        foreach (CaptainAiUsageService::FEATURES as $f) {
            $a = $ours[$f] ?? 0;
            $b = $report['totals'][$f] ?? 0;
            $status = $report['status'];
            if ($status === 'ok' && abs($a - $b) > max(self::ALLOWED[$f], (int) (0.1 * max($a, $b)))) {
                $status = 'different';
                $different = true;
            }
            $row = ['ours' => $a, 'theirs' => $b, 'status' => $status, 'checked_at' => gmdate('Y-m-d H:i:s', $now)];
            $records = $this->factory->system(self::TABLE);
            $have = $records->where(['driver' => $driver, 'day' => $day, 'feature' => $f]);
            $have === []
                ? $records->insert(['driver' => $driver, 'day' => $day, 'feature' => $f] + $row)
                : $records->update((string) $have[0]['id'], $row);
        }
        $this->alert($driver, $day, $different, $report['status'] === 'ok');
    }

    private function alert(string $driver, string $day, bool $different, bool $known): void
    {
        try {
            if ($different) {
                $this->notifications->publish(
                    'AI usage differs from the vendor\'s report',
                    'On ' . $day . ' (UTC) the numbers of ' . $driver . ' and of this system do not match. Open Captain AI, Usage, to compare.',
                    NotificationSeverity::Warning,
                    'captainai',
                    null,
                    null,
                    'captainai',
                    'captainai:usage-check:' . $driver,
                    meta: ['href' => '/captain-ai'],
                );
            } elseif ($known) {
                $this->notifications->dismissByDedupeKey('captainai:usage-check:' . $driver);
            }
        } catch (\Throwable) {
        }
    }
}
