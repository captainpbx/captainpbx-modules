<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiRedis;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use CaptainPbx\Modules\CaptainAi\Vendors\ExplainsProblems;

/** Finds out why an AI vendor failed during a call: no credits left, a wrong key, or no free line. */
final class AgentFaults
{
    private const TABLE = 'captainai_agent_sessions';

    /** Calls older than this are not looked at any more; the vendor only tells how it is now. */
    private const MINUTES = 10;

    /** One question to the vendor serves every call that failed around the same time. */
    private const KEEP_SECONDS = 120;

    public function __construct(
        private readonly Connection $db,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiRedis $redis,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /** Looks at calls that just ended, also those a standby vendor saved. Runs in the minute job. */
    public function explainNew(): int
    {
        $rows = $this->db->select(
            'SELECT * FROM ' . self::TABLE . " WHERE status = 'ended' AND ended_at >= ? AND quality LIKE '%\"error\":\"%' AND quality NOT LIKE '%\"error\":\"\"%' AND quality NOT LIKE '%\"cause\":%' ORDER BY ended_at DESC LIMIT 200",
            [gmdate('Y-m-d H:i:s', time() - 60 * self::MINUTES)],
        );
        foreach ($rows as $row) {
            $this->explain($row);
        }

        return count($rows);
    }

    /**
     * Saves the cause with the call and tells the operator.
     *
     * @param array<string, mixed> $row
     * @return array{vendor: string, cause: string, words: string}|null null when the vendor did not fail
     */
    public function explain(array $row): ?array
    {
        $known = self::of($row, $this->vendors);
        $q = json_decode((string) ($row['quality'] ?? ''), true);
        if ($known === null || !is_array($q) || isset($q['cause'])) {
            return $known;
        }
        $driver = self::driver($row, $q);
        $known['cause'] = $this->cause($driver, (string) $q['error']);
        $this->db->execute(
            'UPDATE ' . self::TABLE . ' SET quality = ? WHERE id = ? AND tenant_id = ?',
            [json_encode($q + ['cause' => $known['cause']], JSON_THROW_ON_ERROR), (string) $row['id'], (string) $row['tenant_id']],
        );
        $this->tell($driver, $known['vendor'], $known['cause']);

        return $known;
    }

    /**
     * What is saved about the fault. No network.
     *
     * @param array<string, mixed> $row
     * @return array{vendor: string, cause: string, words: string}|null
     */
    public static function of(array $row, CaptainAiVendorService $vendors): ?array
    {
        $q = json_decode((string) ($row['quality'] ?? ''), true);
        if (!is_array($q) || ($q['error'] ?? '') === '') {
            return null;
        }
        $driver = self::driver($row, $q);

        return ['vendor' => $vendors->registry()->get($driver)?->name() ?? $driver, 'cause' => (string) ($q['cause'] ?? ''), 'words' => (string) ($q['error_text'] ?? '')];
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $q */
    private static function driver(array $row, array $q): string
    {
        return (string) ($q['error_vendor'] ?? '') ?: (string) $row['vendor'];
    }

    private function cause(string $driver, string $code): string
    {
        $cause = match ($code) {
            'HTTP_401' => ExplainsProblems::BAD_KEY,
            'HTTP_402' => ExplainsProblems::NO_CREDITS,
            'HTTP_429', 'VENDOR_FULL' => ExplainsProblems::BUSY,
            default => '',
        };
        if ($cause !== '') {
            return $cause;
        }
        $kept = 'captainai:problem:' . $driver;
        $cause = $this->redis->cacheGet($kept);
        if ($cause === null) {
            try {
                $cause = $this->vendors->problemOf($driver);
            } catch (\Throwable) {
                $cause = '';
            }
            $this->redis->cacheSet($kept, $cause, self::KEEP_SECONDS);
        }

        return $cause;
    }

    /** Only what the operator has to fix. One alert per vendor and day. */
    private function tell(string $driver, string $name, string $cause): void
    {
        $title = match ($cause) {
            ExplainsProblems::NO_CREDITS => $name . ' credits are used up',
            ExplainsProblems::BAD_KEY => $name . ' refuses the API key',
            default => '',
        };
        if ($title === '') {
            return;
        }
        try {
            $this->notifications->publish(
                $title,
                'Voice agents cannot talk through ' . $name . ' until ' . ($cause === ExplainsProblems::NO_CREDITS ? 'credits are added to the account there.' : 'a working key is saved.') . ' Calls go to the standby vendor or to each agent\'s fallback.',
                NotificationSeverity::Critical,
                'captainai',
                null,
                null,
                'captainai',
                'captainai:vendor-problem:' . $driver . ':' . $cause . ':' . gmdate('Ymd'),
                meta: ['href' => '/captain-ai'],
            );
        } catch (\Throwable) {
        }
    }
}
