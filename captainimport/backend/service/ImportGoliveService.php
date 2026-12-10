<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfBrand;
use CaptainPbx\CaptainCore\Report\Pdf\ReportPdfDocument;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;

final class ImportGoliveService
{
    /** @var list<string> */
    public const CHECKLIST = ['phones', 'dids', 'inbound', 'outbound', 'portal', 'old_box', 'sync_apply'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportPaths $paths,
        private readonly ImportItemSecrets $secrets,
        private readonly AuditHook $audit,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $jobId): array
    {
        $doc = $this->document($jobId);

        return [
            'created' => $doc['created'],
            'updated' => $doc['updated'],
            'skipped' => $doc['skipped'],
            'warnings' => count($doc['warnings']),
            'checklist' => $doc['checklist'],
            'steps' => $doc['steps'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function saveCheck(string $jobId, string $key, bool $checked): array
    {
        if (!in_array($key, self::CHECKLIST, true)) {
            throw new ValidationException(['key' => ['invalid']]);
        }
        $ctx = $this->current->requireTenant();
        $job = $this->job($ctx, $jobId);
        $settings = $this->settings($job);
        $list = is_array($settings['checklist'] ?? null) ? $settings['checklist'] : [];
        $list[$key] = $checked;
        $settings['checklist'] = $list;
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);

        return $this->summary($jobId);
    }

    /**
     * @return array<string, mixed>
     */
    public function document(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->job($ctx, $jobId);
        $settings = $this->settings($job);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $steps = [];
        $skippedRows = [];
        $warnings = [];
        $devices = [];
        foreach (WizardSteps::KEYS as $key) {
            $steps[$key] = ['key' => $key, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        }
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId]) as $row) {
            $step = (string) $row['step_key'];
            if (!isset($steps[$step])) {
                $steps[$step] = ['key' => $step, 'created' => 0, 'updated' => 0, 'skipped' => 0];
            }
            $status = (string) $row['status'];
            $existing = trim((string) ($row['existing_id'] ?? ''));
            if ($status === 'done' && $existing === '') {
                $created++;
                $steps[$step]['created']++;
            } elseif ($status === 'done' || $status === 'same') {
                $updated++;
                $steps[$step]['updated']++;
            } elseif (in_array($status, ['skip', 'skipped', 'blocked'], true)) {
                $skipped++;
                $steps[$step]['skipped']++;
                $skippedRows[] = [
                    'kind' => (string) $row['kind'],
                    'source_key' => (string) $row['source_key'],
                    'codes' => $this->codes($row['issues_json'] ?? null),
                ];
            }
            if (!in_array($status, ['done', 'same'], true)) {
                foreach ($this->issueRows($row['issues_json'] ?? null) as $issue) {
                    $severity = (string) ($issue['severity'] ?? '');
                    if ($severity === 'warning' || $severity === 'info') {
                        $warnings[] = [
                            'step' => $step,
                            'source_key' => (string) $row['source_key'],
                            'code' => (string) ($issue['code'] ?? ''),
                        ];
                    }
                }
            }
            if ((string) $row['kind'] === 'device') {
                $device = $this->device($row['payload_enc'] ?? null);
                if ($device !== null) {
                    $devices[] = $device;
                }
            }
        }
        $checks = [];
        $stored = is_array($settings['checklist'] ?? null) ? $settings['checklist'] : [];
        foreach (self::CHECKLIST as $key) {
            $checks[$key] = !empty($stored[$key]);
        }

        return [
            'job_id' => $jobId,
            'source_kind' => (string) ($job['source_kind'] ?? ''),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'warnings' => array_slice($warnings, 0, 200),
            'steps' => array_values($steps),
            'skipped_rows' => array_slice($skippedRows, 0, 200),
            'devices' => array_slice($devices, 0, 200),
            'custom_files' => $this->customFiles($jobId),
            'checklist' => $checks,
        ];
    }

    public function pdf(string $jobId): string
    {
        $doc = $this->document($jobId);
        $pdf = new ReportPdfDocument(new ReportPdfBrand('CaptainPBX'), 'Import report');
        $pdf->meta([
            ['Job', (string) $doc['job_id']],
            ['Source', (string) $doc['source_kind']],
        ]);
        $pdf->heading('Summary');
        $pdf->paragraph(sprintf(
            'Created %d, updated %d, skipped %d, open warnings %d.',
            $doc['created'],
            $doc['updated'],
            $doc['skipped'],
            count($doc['warnings']),
        ));
        $pdf->table(
            ['Step', 'Created', 'Updated', 'Skipped'],
            array_map(static fn (array $step): array => [
                (string) $step['key'],
                (string) $step['created'],
                (string) $step['updated'],
                (string) $step['skipped'],
            ], $doc['steps']),
        );
        if ($doc['skipped_rows'] !== []) {
            $pdf->heading('Skipped');
            $pdf->table(
                ['Kind', 'Source', 'Reason'],
                array_map(static fn (array $row): array => [
                    (string) $row['kind'],
                    (string) $row['source_key'],
                    implode(', ', $row['codes']),
                ], $doc['skipped_rows']),
            );
        }
        if ($doc['warnings'] !== []) {
            $pdf->heading('Open warnings');
            $pdf->table(
                ['Step', 'Source', 'Code'],
                array_map(static fn (array $row): array => [
                    (string) $row['step'],
                    (string) $row['source_key'],
                    (string) $row['code'],
                ], $doc['warnings']),
            );
        }
        $pdf->heading('Devices');
        if ($doc['devices'] === []) {
            $pdf->paragraph('No devices in this import.');
        } else {
            $pdf->table(
                ['Username', 'MAC', 'Model'],
                array_map(static fn (array $row): array => [
                    (string) $row['username'],
                    (string) $row['mac'],
                    (string) $row['model'],
                ], $doc['devices']),
            );
        }
        $pdf->heading('Custom dialplan files');
        $pdf->paragraph($doc['custom_files'] === [] ? 'None.' : implode(', ', $doc['custom_files']));
        $pdf->heading('Checklist');
        $pdf->table(
            ['Item', 'Checked'],
            array_map(static fn (string $key) => [$key, !empty($doc['checklist'][$key]) ? 'yes' : 'no'], array_keys($doc['checklist'])),
        );

        return $pdf->render();
    }

    public function csv(string $jobId): string
    {
        $doc = $this->document($jobId);
        $lines = ['section,step,kind,source_key,detail'];
        $lines[] = $this->csvLine(['summary', '', '', '', 'created=' . $doc['created'] . ' updated=' . $doc['updated'] . ' skipped=' . $doc['skipped']]);
        foreach ($doc['skipped_rows'] as $row) {
            $lines[] = $this->csvLine(['skipped', '', (string) $row['kind'], (string) $row['source_key'], implode(' ', $row['codes'])]);
        }
        foreach ($doc['devices'] as $row) {
            $lines[] = $this->csvLine(['device', '', 'device', (string) $row['username'], trim((string) $row['mac'] . ' ' . (string) $row['model'])]);
        }
        foreach ($doc['custom_files'] as $name) {
            $lines[] = $this->csvLine(['custom_file', '', '', (string) $name, '']);
        }
        foreach ($doc['checklist'] as $key => $checked) {
            $lines[] = $this->csvLine(['checklist', '', '', (string) $key, $checked ? 'yes' : 'no']);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, mixed>
     */
    public function finish(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->job($ctx, $jobId);
        if ((string) $job['status'] === 'finished') {
            throw new ConflictException('This import is already finished');
        }
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId]) as $step) {
            if (in_array((string) $step['status'], ['running', 'queued', 'undoing'], true)) {
                throw new ConflictException('Wait until the running step finishes');
            }
        }
        $settings = $this->settings($job);
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        $settings['finished'] = true;
        $this->storeReport($jobId);
        $this->unlinkWork($this->paths->stagingFile($jobId));
        $this->unlinkWork($this->paths->uploadFile($jobId));
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'status' => 'finished',
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        $this->audit->record(new AuditEvent(
            'captainimport.job.finish',
            'captainimport_jobs',
            TableKind::TENANT,
            $jobId,
            $ctx->tenantId(),
            null,
            ['retention_until' => $settings['retention_until']],
        ));

        return ['retention_until' => $settings['retention_until']];
    }

    private function storeReport(string $jobId): void
    {
        $dir = $this->paths->jobDir($jobId) . '/report';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $path = $dir . '/import.pdf';
        if (file_put_contents($path, $this->pdf($jobId)) === false) {
            return;
        }
        if (!is_link($path)) {
            @chmod($path, 0640);
        }
    }

    private function unlinkWork(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function job(TenantContext $ctx, string $jobId): array
    {
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function settings(array $job): array
    {
        $raw = $job['settings_json'] ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function issueRows(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $issue) {
            if (is_array($issue)) {
                $out[] = $issue;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function codes(mixed $raw): array
    {
        $codes = [];
        foreach ($this->issueRows($raw) as $issue) {
            $code = (string) ($issue['code'] ?? '');
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return array{username: string, mac: string, model: string}|null
     */
    private function device(mixed $cipher): ?array
    {
        if (!is_string($cipher) || $cipher === '') {
            return null;
        }
        try {
            $payload = $this->secrets->decrypt($cipher);
        } catch (\Throwable) {
            return null;
        }
        $username = '';
        foreach (['username', 'sip_username'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== '') {
                $username = $payload[$key];
                break;
            }
        }
        $mac = isset($payload['mac']) && is_string($payload['mac']) ? $payload['mac'] : '';
        $model = isset($payload['model']) && is_string($payload['model']) ? $payload['model'] : '';
        if ($username === '' && $mac === '' && $model === '') {
            return null;
        }

        return ['username' => $username, 'mac' => $mac, 'model' => $model];
    }

    /**
     * @return list<string>
     */
    private function customFiles(string $jobId): array
    {
        $dir = $this->paths->jobDir($jobId);
        if (!is_dir($dir)) {
            return [];
        }
        $names = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $base = $file->getFilename();
            if (str_contains($base, 'custom') && str_ends_with($base, '.conf')) {
                $names[] = $base;
            }
            if (count($names) >= 50) {
                break;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @param list<string> $cells
     */
    private function csvLine(array $cells): string
    {
        return implode(',', array_map(static function (string $cell): string {
            if (str_contains($cell, ',') || str_contains($cell, '"') || str_contains($cell, "\n")) {
                return '"' . str_replace('"', '""', $cell) . '"';
            }

            return $cell;
        }, $cells));
    }
}
