<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\CallRequest;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\GuardVerdict;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Calling rules every automated call must pass. Kept in one place so later features that use the
 * engine (campaigns, notices) cannot skip them.
 */
final class CallingGuard
{
    /** Hard limits in the recipient's local time. Tenants can narrow these, never widen them. */
    public const EARLIEST = '08:00';
    public const LATEST = '21:00';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public static function normalizeNumber(string $raw): string
    {
        $raw = trim($raw);
        $plus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return ($plus ? '+' : '') . $digits;
    }

    public static function validNumber(string $number, string $dialKind): bool
    {
        $digits = ltrim($number, '+');
        if (!ctype_digit($digits)) {
            return false;
        }
        $len = strlen($digits);

        return $dialKind === 'extension' ? $len >= 2 && $len <= 8 : $len >= 3 && $len <= 20;
    }

    public function check(CallRequest $request, DateTimeImmutable $nowUtc): GuardVerdict
    {
        $number = self::normalizeNumber($request->number);
        if (!self::validNumber($number, $request->dialKind)) {
            return new GuardVerdict(false, 'invalid_number');
        }
        if ($this->suppressed($request->tenantId, $number)) {
            return new GuardVerdict(false, 'suppressed');
        }
        if ($request->isTest) {
            return new GuardVerdict(true);
        }
        if ($request->dialKind === 'pstn' && !$request->allowInternational && $this->isInternational($number, $request->homeCountryCode)) {
            return new GuardVerdict(false, 'international');
        }
        $window = $request->window;
        if ($window !== null) {
            $next = self::nextOpening($window, $nowUtc);
            if ($next === null) {
                return new GuardVerdict(false, 'window');
            }
            if ($next > $nowUtc) {
                return new GuardVerdict(false, 'window', $next->format('Y-m-d H:i:s'));
            }
        }
        if ($request->dailyCap > 0) {
            $tz = new DateTimeZone($window['timezone'] ?? 'UTC');
            $midnight = $nowUtc->setTimezone($tz)->setTime(0, 0);
            $used = $this->touchesToday($request->tenantId, $number, $request->tag, $midnight->setTimezone(new DateTimeZone('UTC')));
            if ($used >= $request->dailyCap) {
                $tomorrow = $midnight->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));
                $retry = $window !== null ? self::nextOpening($window, $tomorrow) : $tomorrow;

                return new GuardVerdict(false, 'daily_cap', $retry?->format('Y-m-d H:i:s'));
            }
        }

        return new GuardVerdict(true);
    }

    /**
     * Earliest UTC moment at or after $fromUtc that falls inside the window, or null when the window
     * has no open day at all.
     *
     * @param array{timezone: string, days: list<int>, start: string, end: string} $window
     */
    public static function nextOpening(array $window, DateTimeImmutable $fromUtc): ?DateTimeImmutable
    {
        try {
            $tz = new DateTimeZone($window['timezone'] !== '' ? $window['timezone'] : 'UTC');
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
        }
        $days = array_values(array_filter(array_map('intval', $window['days']), static fn (int $d): bool => $d >= 1 && $d <= 7));
        if ($days === []) {
            return null;
        }
        [$start, $end] = self::clampHours((string) $window['start'], (string) $window['end']);
        if ($start >= $end) {
            return null;
        }
        $local = $fromUtc->setTimezone($tz);
        for ($i = 0; $i < 8; $i++) {
            $day = $local->modify('+' . $i . ' day');
            if (!in_array((int) $day->format('N'), $days, true)) {
                continue;
            }
            [$sh, $sm] = array_map('intval', explode(':', $start));
            [$eh, $em] = array_map('intval', explode(':', $end));
            $open = $day->setTime($sh, $sm);
            $close = $day->setTime($eh, $em);
            if ($i === 0) {
                if ($local >= $open && $local < $close) {
                    return $fromUtc;
                }
                if ($local >= $close) {
                    continue;
                }
            }

            return $open->setTimezone(new DateTimeZone('UTC'));
        }

        return null;
    }

    /** @return array{0: string, 1: string} */
    public static function clampHours(string $start, string $end): array
    {
        $fmt = static fn (string $t, string $fallback): string => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1 ? $t : $fallback;
        $start = max($fmt($start, '09:00'), self::EARLIEST);
        $end = min($fmt($end, '19:00'), self::LATEST);

        return [$start, $end];
    }

    private function isInternational(string $number, ?string $home): bool
    {
        if (str_starts_with($number, '+')) {
            $rest = substr($number, 1);
        } elseif (str_starts_with($number, '00')) {
            $rest = substr($number, 2);
        } else {
            return false;
        }
        $home = preg_replace('/\D/', '', (string) $home) ?? '';

        return $home === '' || !str_starts_with($rest, $home);
    }

    private function suppressed(string $tenantId, string $number): bool
    {
        $row = $this->connection->selectOne(
            'SELECT 1 AS hit FROM outreach_suppressions WHERE tenant_id = ? AND address = ? LIMIT 1',
            [$tenantId, $number],
        );

        return $row !== null;
    }

    private function touchesToday(string $tenantId, string $number, string $tag, DateTimeImmutable $sinceUtc): int
    {
        $row = $this->connection->selectOne(
            'SELECT COUNT(DISTINCT request_tag) AS c FROM outreach_attempts'
            . ' WHERE tenant_id = ? AND number = ? AND is_test = 0 AND request_tag <> ? AND created_at >= ?',
            [$tenantId, $number, $tag, $sinceUtc->format('Y-m-d H:i:s')],
        );

        return (int) ($row['c'] ?? 0);
    }
}
