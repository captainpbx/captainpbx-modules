<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

use CaptainPbx\CaptainCore\Importing\ImportIssue;

final class HistoryRetention
{
    /**
     * @param array<string, mixed> $license
     * @param list<array<string, mixed>> $records
     * @return list<ImportIssue>
     */
    public static function forRecords(array $license, array $records, string $stepKey): array
    {
        $issues = [];
        $now = time();
        if ($stepKey === 'history') {
            $cdrDays = self::days($license['cdr_records_days'] ?? null);
            $recDays = self::days($license['recordings_days'] ?? null);
            $oldestCdr = null;
            $oldestRec = null;
            foreach ($records as $record) {
                $kind = (string) ($record['kind'] ?? '');
                $at = self::stamp($record);
                if ($at === null) {
                    continue;
                }
                if ($kind === 'cdr_record' && ($oldestCdr === null || $at < $oldestCdr)) {
                    $oldestCdr = $at;
                }
                if ($kind === 'recording_item' && ($oldestRec === null || $at < $oldestRec)) {
                    $oldestRec = $at;
                }
            }
            if ($cdrDays !== null && $oldestCdr !== null && $oldestCdr < $now - ($cdrDays * 86400)) {
                $issues[] = self::blocker('retention_cdr', $cdrDays);
            }
            if ($recDays !== null && $oldestRec !== null && $oldestRec < $now - ($recDays * 86400)) {
                $issues[] = self::blocker('retention_recordings', $recDays);
            }
        }
        if ($stepKey === 'voicemail_messages') {
            $max = (int) ($license['voicemail_max_mb'] ?? 0);
            if ($max > 0) {
                $bytes = 0;
                foreach ($records as $record) {
                    if ((string) ($record['kind'] ?? '') !== 'vm_message') {
                        continue;
                    }
                    $bytes += (int) ($record['bytes'] ?? 0);
                }
                if ($bytes > $max * 1048576) {
                    $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'retention_voicemail', 'voicemail_max_mb', [
                        'bytes' => $bytes,
                        'allowed_mb' => $max,
                    ], ['choices' => ['shorten_range', 'raise_limit']]);
                }
            }
        }

        return $issues;
    }

    private static function days(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;

        return $n > 0 ? $n : null;
    }

    private static function stamp(array $record): ?int
    {
        $raw = trim((string) ($record['start_at'] ?? $record['received_at'] ?? ''));
        if ($raw === '') {
            return null;
        }
        $ts = strtotime($raw . ' UTC');

        return $ts === false ? null : $ts;
    }

    private static function blocker(string $code, int $days): ImportIssue
    {
        return new ImportIssue(ImportIssue::BLOCKER, $code, 'range', [
            'days' => $days,
        ], ['choices' => ['shorten_range', 'raise_limit']]);
    }
}
