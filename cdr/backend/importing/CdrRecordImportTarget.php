<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Cdr\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;

final class CdrRecordImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'cdr_record';
    }

    public function dependsOn(): array
    {
        return ['trunk'];
    }

    public function naturalKey(array $record): string
    {
        $linked = trim((string) ($record['linkedid'] ?? ''));
        if ($linked === '') {
            $linked = trim((string) ($record['uniqueid'] ?? ''));
        }

        return 'cdr:' . $linked;
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $linked = substr($naturalKey, 4);
            if ($linked === '') {
                return null;
            }
            foreach ($this->factory->tenant('cdr_records', $tenant)->where(['linkedid' => $linked]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (trim((string) ($record['uniqueid'] ?? '')) === '') {
            return [new ImportIssue(ImportIssue::BLOCKER, 'uniqueid_missing', 'uniqueid')];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $linked = trim((string) ($record['linkedid'] ?? ''));
            if ($linked === '') {
                $linked = trim((string) ($record['uniqueid'] ?? ''));
            }
            $trunkId = null;
            $trunkRef = trim((string) ($record['trunk_ref'] ?? ''));
            if ($trunkRef !== '') {
                $resolved = $refs->get($trunkRef);
                if (is_string($resolved) && $resolved !== '' && $resolved !== 'pending') {
                    $trunkId = $resolved;
                }
            }
            $fields = [
                'uniqueid' => substr((string) ($record['uniqueid'] ?? ''), 0, 64),
                'linkedid' => substr($linked, 0, 64),
                'sequence' => 0,
                'cel_row_id' => null,
                'source' => substr((string) ($record['source'] ?? ''), 0, 64),
                'destination' => substr((string) ($record['destination'] ?? ''), 0, 64),
                'original_destination' => substr((string) ($record['original_destination'] ?? ''), 0, 64),
                'start_at' => $this->nullable((string) ($record['start_at'] ?? '')),
                'answer_at' => $this->nullable((string) ($record['answer_at'] ?? '')),
                'end_at' => $this->nullable((string) ($record['end_at'] ?? '')),
                'duration' => (int) ($record['duration'] ?? 0),
                'billsec' => (int) ($record['billsec'] ?? 0),
                'disposition' => substr((string) ($record['disposition'] ?? 'FAILED'), 0, 32),
                'hangup_cause' => null,
                'direction' => substr((string) ($record['direction'] ?? 'unknown'), 0, 16),
                'did' => $this->nullable(substr((string) ($record['did'] ?? ''), 0, 64)),
                'trunk_name' => $this->nullable(substr((string) ($record['trunk_name'] ?? ''), 0, 128)),
                'trunk_id' => $trunkId,
                'ringsec' => max(0, (int) ($record['duration'] ?? 0) - (int) ($record['billsec'] ?? 0)),
                'recording_relative' => null,
                'recording_uniqueid' => null,
                'orig_channel' => $this->nullable(substr((string) ($record['orig_channel'] ?? ''), 0, 128)),
            ];
            if ($existing === null) {
                $id = $this->factory->tenant('cdr_records', $tenant)->insert($fields);

                return new ImportOutcome(ImportOutcome::CREATED, $id);
            }
            unset($fields['recording_relative'], $fields['recording_uniqueid']);
            $this->factory->tenant('cdr_records', $tenant)->update($existing->id, $fields);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, fn (): array => $this->factory->tenant('cdr_records', $tenant)->find($id) ?? []);
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            unset($snapshot['id'], $snapshot['tenant_id'], $snapshot['created_at'], $snapshot['updated_at']);
            $this->factory->tenant('cdr_records', $tenant)->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $this->factory->tenant('cdr_records', $tenant)->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->tenants->run($tenant, function () use ($tenant): void {
            $this->rebuild($tenant);
        });
    }

    private function rebuild(TenantContext $tenant): void
    {
        $days = [];
        foreach ($this->factory->tenant('cdr_records', $tenant)->all() as $row) {
            $day = substr((string) ($row['start_at'] ?? ''), 0, 10);
            if ($day === '') {
                continue;
            }
            $bucket = $days[$day] ?? [
                'calls' => 0,
                'answered' => 0,
                'talk' => 0,
                'inbound' => 0,
                'outbound' => 0,
                'internal' => 0,
                'missed' => 0,
            ];
            $bucket['calls']++;
            $answered = strtoupper((string) ($row['disposition'] ?? '')) === 'ANSWERED';
            if ($answered) {
                $bucket['answered']++;
            }
            $bucket['talk'] += (int) ($row['billsec'] ?? 0);
            $dir = (string) ($row['direction'] ?? '');
            if (isset($bucket[$dir]) && $dir !== 'calls' && $dir !== 'answered' && $dir !== 'talk' && $dir !== 'missed') {
                $bucket[$dir]++;
            }
            if ($dir === 'inbound' && !$answered) {
                $bucket['missed']++;
            }
            $days[$day] = $bucket;
        }
        $table = $this->factory->tenant('cdr_report_daily', $tenant);
        foreach ($table->all() as $existing) {
            $table->delete((string) $existing['id']);
        }
        foreach ($days as $day => $bucket) {
            $table->insert([
                'day' => $day,
                'calls' => $bucket['calls'],
                'answered' => $bucket['answered'],
                'failed' => max(0, $bucket['calls'] - $bucket['answered']),
                'talk_seconds' => $bucket['talk'],
                'inbound' => $bucket['inbound'],
                'outbound' => $bucket['outbound'],
                'internal' => $bucket['internal'],
                'missed' => $bucket['missed'],
            ]);
        }
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
