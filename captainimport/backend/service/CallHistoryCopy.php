<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportBulkTargetRegistry;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Map\HistoryMapper;

/**
 * Copies call history when the import is written. The call log is read once, as a stream, and only the range the
 * admin chose is copied, plus every call that has a recording so each recording plays from the call report.
 */
final class CallHistoryCopy
{
    /** Range choices on the Call history step, in months; 0 = everything. */
    public const RANGES = ['3m' => 3, '6m' => 6, '1y' => 12, 'all' => 0];

    public const DEFAULT_RANGE = '3m';

    private const LINKS_FILE = 'call-links.json';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ImportMapService $map,
        private readonly HistoryMapper $history,
        private readonly ImportBulkTargetRegistry $bulk,
        private readonly ImportPaths $paths,
        private readonly TenantLookup $tenantLookup,
    ) {
    }

    /**
     * @param array<string, mixed> $job
     */
    public static function range(array $job): string
    {
        $settings = self::settings($job);
        $range = (string) ($settings['history_range'] ?? self::DEFAULT_RANGE);

        return array_key_exists($range, self::RANGES) ? $range : self::DEFAULT_RANGE;
    }

    /**
     * When the backup was taken: from the archive name (year, month, day, time), else when the import began.
     *
     * @param array<string, mixed> $job
     */
    public static function backupDate(array $job): string
    {
        $label = (string) ($job['source_label'] ?? '');
        if (preg_match('/(20\d{2})(\d{2})(\d{2})-\d{6}/', $label, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        $created = (string) ($job['created_at'] ?? '');

        return $created !== '' ? substr($created, 0, 10) : gmdate('Y-m-d');
    }

    /**
     * First day of calls to copy ('' = everything), counted back from the backup date. A plan limit on how long
     * call history is kept shortens it further.
     *
     * @param array<string, mixed> $job
     */
    public function cutoff(array $job, ?TenantContext $ctx = null): string
    {
        $months = self::RANGES[self::range($job)];
        $cutoff = '';
        if ($months > 0) {
            $base = new \DateTimeImmutable(self::backupDate($job) . ' 00:00:00', new \DateTimeZone('UTC'));
            $cutoff = $base->modify('-' . $months . ' months')->format('Y-m-d');
        }
        if ($ctx !== null) {
            $license = $this->tenantLookup->license($ctx->tenantId());
            $days = (int) ($license['cdr_records_days'] ?? 0);
            if ($days > 0) {
                $limit = gmdate('Y-m-d', time() - $days * 86400);
                if ($cutoff === '' || $limit > $cutoff) {
                    $cutoff = $limit;
                }
            }
        }

        return $cutoff;
    }

    /**
     * @param callable(int $kept): void $progress
     * @return array{read: int, kept: int, written: int, with_recording: int}
     */
    public function copy(TenantContext $ctx, string $jobId, ImportRefs $refs, callable $progress): array
    {
        $target = $this->bulk->get('cdr_record');
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) ?? [];
        if ($target === null) {
            return ['read' => 0, 'kept' => 0, 'written' => 0, 'with_recording' => 0];
        }
        $options = $this->map->historyOptions($jobId, $job);
        $options['cutoff'] = $this->cutoff($job, $ctx);
        $written = 0;
        $kept = 0;
        // Run below normal priority so calls on the new system are not disturbed.
        if (function_exists('proc_nice')) {
            @proc_nice(10);
        }
        $stats = $this->history->streamCalls(
            $this->paths->jobDir($jobId) . '/history',
            $options,
            function (array $batch) use ($target, $ctx, $jobId, $refs, &$written, &$kept, $progress): void {
                $written += $target->writeBatch($ctx, $batch, $jobId, $refs);
                $kept += count($batch);
                $progress($kept);
                usleep(20000);
            },
        );
        $target->finish($ctx);
        @file_put_contents(
            $this->paths->jobDir($jobId) . '/' . self::LINKS_FILE,
            json_encode($stats['links'], JSON_THROW_ON_ERROR),
            LOCK_EX,
        );

        return ['read' => $stats['read'], 'kept' => $stats['kept'], 'written' => $written, 'with_recording' => $stats['with_recording']];
    }

    /**
     * Which call a recording belongs to, as found while copying calls.
     *
     * @return array<string, string>
     */
    public function links(string $jobId): array
    {
        $raw = @file_get_contents($this->paths->jobDir($jobId) . '/' . self::LINKS_FILE);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? array_map('strval', $data) : [];
    }

    /**
     * Point a recording at its call: by file name first, then by the recorded leg's id.
     *
     * @param array<string, mixed> $record
     * @param array<string, string> $links
     * @return array<string, mixed>
     */
    public static function linkRecording(array $record, array $links): array
    {
        $file = (string) ($record['file_name'] ?? basename((string) ($record['audio_path'] ?? '')));
        $uid = (string) ($record['cdr_uniqueid'] ?? '');
        $linked = $links['file:' . $file] ?? ($uid !== '' ? ($links['uid:' . $uid] ?? null) : null);
        if ($linked !== null && $linked !== '') {
            $record['linkedid'] = $linked;
        }

        return $record;
    }

    public function undo(TenantContext $ctx, string $jobId): int
    {
        $target = $this->bulk->get('cdr_record');

        return $target === null ? 0 : $target->removeImported($ctx, $jobId);
    }

    public function copied(TenantContext $ctx, string $jobId): int
    {
        $target = $this->bulk->get('cdr_record');

        return $target === null ? 0 : $target->countImported($ctx, $jobId);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function settings(array $job): array
    {
        $raw = $job['settings_json'] ?? null;
        $settings = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($settings) ? $settings : [];
    }
}
