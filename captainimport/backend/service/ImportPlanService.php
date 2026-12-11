<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

/**
 * The import plan: what the backup holds, by area, and what happens to every module in it.
 * Read-only; built from the scan (detected_json) and the staging counts, before anything is mapped.
 */
final class ImportPlanService
{
    /** area key => [staged table, review step] */
    private const AREAS = [
        'people' => ['userman_users', 'people'],
        'teams' => ['userman_groups', 'teams'],
        'extensions' => ['core_users', 'desks'],
        'mailboxes' => ['voicemail_mailboxes', 'desks'],
        'contacts' => ['contactmanager_group_entries', 'contacts'],
        'trunks' => ['core_trunks', 'trunks'],
        'outbound' => ['outbound_routes', 'outbound'],
        'inbound' => ['core_incoming', 'inbound'],
        'ringgroups' => ['ringgroups', 'handling'],
        'queues' => ['queues_config', 'handling'],
        'ivrs' => ['ivr_details', 'handling'],
        'timeconditions' => ['timeconditions', 'handling'],
        'conferences' => ['meetme', 'handling'],
        'paging' => ['paging_config', 'handling'],
        'parking' => ['parkplus', 'handling'],
        'recordings' => ['recordings', 'sounds'],
        'announcements' => ['announcement', 'sounds'],
    ];

    private const ORDER = ['partial' => 0, 'not_supported' => 1, 'imported' => 2, 'not_needed' => 3, 'empty' => 4];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $detected = self::decode($job['detected_json'] ?? null);
        $stage = [];
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'stage']) as $row) {
            $stage = self::decode($row['counts_json'] ?? null);
        }

        return self::build($detected, $stage);
    }

    /**
     * Pure so it can be tested without a job.
     *
     * @param array<string, mixed> $detected
     * @param array<string, mixed> $stage
     * @return array<string, mixed>
     */
    public static function build(array $detected, array $stage): array
    {
        $tables = is_array($stage['tables'] ?? null) ? $stage['tables'] : [];
        $dropped = is_array($stage['dropped'] ?? null) ? $stage['dropped'] : [];
        $rows = is_array($stage['module_rows'] ?? null) ? $stage['module_rows'] : [];
        // Older stagings only kept the names of dropped keys.
        $namesOnly = is_array($stage['skipped_keys'] ?? null) ? $stage['skipped_keys'] : [];
        $detail = $dropped !== [] || $rows !== [];
        $classes = is_array($detected['classes'] ?? null) ? $detected['classes'] : [];
        $media = is_array($detected['media_counts'] ?? null) ? $detected['media_counts'] : [];

        $areas = [];
        foreach (self::AREAS as $key => [$table, $step]) {
            $n = (int) ($tables[$table] ?? 0);
            if ($n > 0) {
                $areas[] = ['key' => $key, 'count' => $n, 'step' => $step];
            }
        }
        $sounds = (int) ($media['sound'] ?? 0);
        if ($sounds > 0) {
            $areas[] = ['key' => 'sound_files', 'count' => $sounds, 'step' => 'sounds'];
        }
        $moh = (int) ($media['moh_customer'] ?? 0);
        if ($moh > 0) {
            $areas[] = ['key' => 'music_files', 'count' => $moh, 'step' => 'sounds'];
        }
        $vm = (int) ($classes['vm'] ?? 0);
        if ($vm > 0) {
            $areas[] = ['key' => 'voicemail_files', 'count' => $vm, 'step' => 'voicemail_messages'];
        }
        if ((int) ($classes['cdr_db'] ?? 0) > 0) {
            $areas[] = ['key' => 'call_history', 'count' => null, 'step' => 'history'];
        }

        $ids = [];
        foreach (is_array($detected['modules'] ?? null) ? $detected['modules'] : [] as $name) {
            if (is_string($name) && trim($name) !== '') {
                $ids[strtolower(trim($name))] = trim($name);
            }
        }
        foreach (array_keys($dropped + $namesOnly + $rows) as $name) {
            $ids[strtolower((string) $name)] ??= (string) $name;
        }

        $modules = [];
        $summary = ['imported' => 0, 'partial' => 0, 'not_supported' => 0, 'not_needed' => 0, 'empty' => 0];
        foreach ($ids as $id => $name) {
            $reg = CoverageRegistry::module($id);
            $records = [];
            $options = 0;
            foreach ((array) ($dropped[$id] ?? []) as $key => $n) {
                $n = (int) $n;
                if (CoverageRegistry::isOptionKey(explode('.', (string) $key)[0])) {
                    $options += $n;
                } elseif ($n > 0) {
                    $records[(string) $key] = $n;
                }
            }
            if (!$detail) {
                foreach ((array) ($namesOnly[$id] ?? []) as $key) {
                    if (!CoverageRegistry::isOptionKey(explode('.', (string) $key)[0])) {
                        $records[(string) $key] = null;
                    }
                }
            }
            $copied = isset($rows[$id]) ? (int) $rows[$id] : null;
            $left = array_sum(array_map(static fn ($n): int => (int) $n, $records));
            $status = $reg['status'];
            if ($status === 'imported' && $records !== []) {
                $status = 'partial';
            } elseif ($status === 'not_supported' && $detail && $left === 0 && (int) $copied === 0 && $options === 0) {
                $status = 'empty';
            }
            $summary[$status]++;
            $modules[] = [
                'id' => $id,
                'name' => $name,
                'area' => $reg['area'],
                'status' => $status,
                'reason' => $reg['reason'],
                'known' => $reg['known'],
                'steps' => $reg['steps'],
                'rows' => $copied,
                'left_behind' => $records,
                'options_left' => $options,
            ];
        }
        usort($modules, static fn (array $a, array $b): int => [self::ORDER[$a['status']] ?? 9, $a['id']] <=> [self::ORDER[$b['status']] ?? 9, $b['id']]);

        return [
            'format' => $detected['format'] ?? null,
            'version' => $detected['source_version'] ?? null,
            'areas' => $areas,
            'summary' => $summary,
            'modules' => $modules,
            'detail' => $detail,
            'custom' => [
                'files' => (int) ($classes['custom_tree'] ?? 0),
                'dialplan' => (int) ($classes['custom_conf'] ?? 0),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $out = json_decode($json, true);

        return is_array($out) ? $out : [];
    }
}
