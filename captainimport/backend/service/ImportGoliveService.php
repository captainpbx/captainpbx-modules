<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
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

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportPaths $paths,
        private readonly ImportItemSecrets $secrets,
        private readonly AuditHook $audit,
        private readonly ImportApplyService $apply,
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
            'failed' => $doc['failed'],
            'warnings' => count($doc['warnings']),
            'steps' => $doc['steps'],
            'trunks_off' => $this->trunksOff($jobId),
        ];
    }

    /**
     * Trunks this import created that are still switched off. They come in off so nobody dials out through them
     * by mistake while the old system is still live.
     *
     * @return list<array{id: string, name: string}>
     */
    private function trunksOff(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId, 'kind' => 'trunk']) as $row) {
            if ((string) $row['action'] !== 'created') {
                continue;
            }
            $trunk = $this->factory->tenant('trunks_trunks', $ctx)->find((string) $row['captain_id']);
            if ($trunk !== null && empty($trunk['enabled'])) {
                $out[] = ['id' => (string) $trunk['id'], 'name' => (string) $trunk['name']];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function document(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $job = $this->job($ctx, $jobId);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $steps = [];
        $skippedRows = [];
        $warnings = [];
        $devices = [];
        $phones = $this->createdPhones($ctx, $jobId);
        foreach (WizardSteps::KEYS as $key) {
            $steps[$key] = ['key' => $key, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        }
        $failed = 0;
        foreach ($this->factory->tenant('captainimport_items', $ctx)->where(['job_id' => $jobId]) as $row) {
            $step = (string) $row['step_key'];
            if (!isset($steps[$step])) {
                $steps[$step] = ['key' => $step, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
            }
            $status = (string) $row['status'];
            $existing = trim((string) ($row['existing_id'] ?? ''));
            if ($status === 'done' && $existing === '') {
                $created++;
                $steps[$step]['created']++;
            } elseif ($status === 'done' || $status === 'same') {
                $updated++;
                $steps[$step]['updated']++;
            } elseif ($status === 'failed') {
                $failed++;
                $steps[$step]['failed']++;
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
                $device = $this->device($row['payload_enc'] ?? null, $phones[(string) $row['source_key']] ?? []);
                if ($device !== null) {
                    $devices[] = $device;
                }
            }
        }

        return [
            'job_id' => $jobId,
            'source_kind' => (string) ($job['source_kind'] ?? ''),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'warnings' => array_slice($warnings, 0, 200),
            'steps' => array_values($steps),
            'skipped_rows' => array_slice($skippedRows, 0, 200),
            'devices' => $devices,
            'custom_files' => $this->customFiles($jobId),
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
                ['Extension', 'Phone', 'Username'],
                array_map(static fn (array $row): array => [
                    (string) $row['extension'],
                    (string) $row['label'],
                    (string) $row['username'],
                ], $doc['devices']),
            );
        }
        $pdf->heading('Custom dialplan files');
        $pdf->paragraph($doc['custom_files'] === [] ? 'None.' : implode(', ', $doc['custom_files']));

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
            $lines[] = $this->csvLine(['device', '', 'device', (string) $row['username'], trim((string) $row['extension'] . ' ' . (string) $row['label'])]);
        }
        foreach ($doc['custom_files'] as $name) {
            $lines[] = $this->csvLine(['custom_file', '', '', (string) $name, '']);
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
        $this->storeReport($jobId);
        if ($this->apply->beginCommit($jobId)) {
            return ['committing' => true];
        }
        $settings = $this->settings($job);
        $settings['retention_until'] = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        $settings['finished'] = true;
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
     * The phones this import made or matched, by source key. Their login is only known once they exist.
     *
     * @return array<string, array<string, mixed>>
     */
    private function createdPhones(TenantContext $ctx, string $jobId): array
    {
        $rows = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
            $rows[(string) $row['id']] = $row;
        }
        $out = [];
        foreach ($this->factory->tenant('captainimport_ledger', $ctx)->where(['job_id' => $jobId, 'kind' => 'device']) as $row) {
            $phone = $rows[(string) $row['captain_id']] ?? null;
            if ($phone !== null) {
                $out[(string) $row['source_key']] = $phone;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $phone
     * @return array{extension: string, label: string, username: string}|null
     */
    private function device(mixed $cipher, array $phone): ?array
    {
        if (!is_string($cipher) || $cipher === '') {
            return null;
        }
        try {
            $payload = $this->secrets->decrypt($cipher);
        } catch (\Throwable) {
            return null;
        }
        $extension = (string) preg_replace('/^number:/', '', trim((string) ($payload['extension_ref'] ?? '')));
        $label = trim((string) ($phone['label'] ?? $payload['label'] ?? ''));
        if ($extension === '' && $label === '') {
            return null;
        }

        return [
            'extension' => $extension,
            'label' => $label,
            'username' => EndpointName::authUserFromEndpoint((string) ($phone['endpoint_id'] ?? '')),
        ];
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
