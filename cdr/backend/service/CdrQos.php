<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

/** Best-effort MOS from Asterisk RTCP. Scores stored as hundredths (350 = 3.50). */
final class CdrQos
{
    public const POOR_BELOW = 350;
    public const FAIR_BELOW = 400;

    /**
     * @param array<string, mixed> $payload
     * @return array{mos_x100: int, rtp_jitter_ms: int, rtp_lost_x100: int, rtp_rtt_ms: int}|null
     */
    public static function fromPayload(array $payload): ?array
    {
        $mos = self::parseMos((string) ($payload['mos'] ?? ''));
        if ($mos === null) {
            return null;
        }
        $rx = self::nonNegInt($payload['rx'] ?? $payload['rxcount'] ?? 0);
        $lost = self::nonNegInt($payload['lost'] ?? $payload['lp'] ?? 0);
        $lostPct = 0;
        if ($rx > 0 && $lost > 0) {
            $lostPct = (int) round(($lost / $rx) * 10000);
        } elseif ($lost > 0 && $lost <= 10000) {
            $lostPct = $lost;
        }

        return [
            'mos_x100' => $mos,
            'rtp_jitter_ms' => (int) round(self::parseFloat((string) ($payload['jitter'] ?? '0'))),
            'rtp_lost_x100' => $lostPct,
            'rtp_rtt_ms' => (int) round(self::parseFloat((string) ($payload['rtt'] ?? '0'))),
        ];
    }

    public static function quality(?int $mosX100): string
    {
        if ($mosX100 === null || $mosX100 <= 0) {
            return 'unknown';
        }
        if ($mosX100 < self::POOR_BELOW) {
            return 'poor';
        }
        if ($mosX100 < self::FAIR_BELOW) {
            return 'fair';
        }

        return 'good';
    }

    public static function mosFloat(?int $mosX100): ?float
    {
        if ($mosX100 === null || $mosX100 <= 0) {
            return null;
        }

        return round($mosX100 / 100, 2);
    }

    public static function parseMos(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '0' || str_starts_with($raw, '0.000')) {
            return null;
        }
        if (!is_numeric($raw)) {
            return null;
        }
        $value = (float) $raw;
        if ($value < 0.0 || $value > 100.0) {
            return null;
        }
        // Asterisk 22 CHANNEL(rtcp,*mes,*) is Media Experience Score 0–100 (MOS × 20).
        if ($value > 5.0) {
            $value = $value / 20.0;
            if ($value < 1.0) {
                $value = 1.0;
            }
        }
        if ($value < 1.0) {
            return null;
        }

        return (int) round(min(5.0, $value) * 100);
    }

    /**
     * @param array<string, mixed> $row
     * @param array{mos_x100: int, rtp_jitter_ms: int, rtp_lost_x100: int, rtp_rtt_ms: int} $sample
     * @return array<string, int>
     */
    public static function mergeIntoRow(array $row, array $sample): array
    {
        $patch = [];
        $curMos = self::intOrNull($row['mos_x100'] ?? null);
        if ($curMos === null || $sample['mos_x100'] < $curMos) {
            $patch['mos_x100'] = $sample['mos_x100'];
        }
        $curJit = (int) ($row['rtp_jitter_ms'] ?? 0);
        if ($sample['rtp_jitter_ms'] > $curJit) {
            $patch['rtp_jitter_ms'] = $sample['rtp_jitter_ms'];
        }
        $curLost = (int) ($row['rtp_lost_x100'] ?? 0);
        if ($sample['rtp_lost_x100'] > $curLost) {
            $patch['rtp_lost_x100'] = $sample['rtp_lost_x100'];
        }
        $curRtt = (int) ($row['rtp_rtt_ms'] ?? 0);
        if ($sample['rtp_rtt_ms'] > $curRtt) {
            $patch['rtp_rtt_ms'] = $sample['rtp_rtt_ms'];
        }

        return $patch;
    }

    private static function parseFloat(string $raw): float
    {
        $raw = trim($raw);
        if ($raw === '' || !is_numeric($raw)) {
            return 0.0;
        }

        return max(0.0, (float) $raw);
    }

    private static function nonNegInt(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        $raw = trim((string) $value);
        if ($raw === '' || !is_numeric($raw)) {
            return 0;
        }

        return max(0, (int) round((float) $raw));
    }

    private static function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;

        return $n > 0 ? $n : null;
    }
}
