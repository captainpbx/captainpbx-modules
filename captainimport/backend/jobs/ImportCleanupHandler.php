<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Jobs;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;

final class ImportCleanupHandler implements JobHandler
{
    public function __construct(
        private readonly ImportPaths $paths,
        private readonly RecordsFactory $factory,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainimport.cleanup';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $keep = [];
        foreach ($this->factory->global('tenants_tenants')->all() as $tenant) {
            $tenantId = (string) ($tenant['id'] ?? '');
            if ($tenantId === '') {
                continue;
            }
            $ctx = TenantContext::forTenant($tenantId);
            foreach ($this->factory->tenant('captainimport_jobs', $ctx)->all() as $job) {
                $status = (string) ($job['status'] ?? '');
                $jobId = (string) $job['id'];
                if (in_array($status, ['open', 'running'], true)) {
                    $keep[$jobId] = true;
                    continue;
                }
                if (!in_array($status, ['finished', 'cancelled'], true)) {
                    continue;
                }
                $keep[$jobId] = true;
                $until = $this->retentionUntil($job['settings_json'] ?? null);
                if ($until !== null && $until <= time()) {
                    $this->paths->pruneExpired($jobId);
                    $this->purgeUndo($ctx, $jobId);
                }
            }
        }
        $removed = $this->paths->removeJobDirsExcept($keep);

        return 'removed=' . $removed;
    }

    private function retentionUntil(mixed $raw): ?int
    {
        $settings = [];
        if (is_array($raw)) {
            $settings = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $settings = is_array($decoded) ? $decoded : [];
        }
        $until = (string) ($settings['retention_until'] ?? '');
        if ($until === '') {
            return null;
        }
        $stamp = strtotime($until . ' UTC');

        return $stamp === false ? null : $stamp;
    }

    private function purgeUndo(TenantContext $ctx, string $jobId): void
    {
        foreach (['captainimport_items', 'captainimport_ledger', 'captainimport_decisions'] as $table) {
            foreach ($this->factory->tenant($table, $ctx)->where(['job_id' => $jobId]) as $row) {
                $this->factory->tenant($table, $ctx)->delete((string) $row['id']);
            }
        }
    }
}
