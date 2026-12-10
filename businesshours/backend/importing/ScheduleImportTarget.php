<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\BusinessHours\Service\BusinessHoursService;

final class ScheduleImportTarget implements ImportTarget
{
    public function __construct(
        private readonly BusinessHoursService $hours,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'businesshours_schedule';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));

        return $source !== '' ? $source : 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($name, $naturalKey): ?ImportExisting {
            foreach ($this->hours->listSchedules() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($naturalKey !== '' && str_contains((string) ($row['notes'] ?? ''), $naturalKey)) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $intervals = $record['intervals'] ?? [];
        if (!is_array($intervals) || $intervals === []) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'pattern_invalid', 'intervals')];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $intervals = is_array($record['intervals'] ?? null) ? $record['intervals'] : [];
        if ($name === '' || $intervals === []) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $source = trim((string) ($record['source_id'] ?? ''));

        return $this->tenants->run($tenant, function () use ($name, $intervals, $source, $mode, $refs): ImportOutcome {
            foreach ($this->hours->listSchedules() as $row) {
                $same = strtolower((string) ($row['name'] ?? '')) === strtolower($name)
                    || ($source !== '' && str_contains((string) ($row['notes'] ?? ''), $source));
                if ($same) {
                    $id = (string) $row['id'];
                    $refs->put($source !== '' ? $source : 'name:' . strtolower($name), $id);

                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        $id,
                    );
                }
            }
            $created = $this->hours->createSchedule([
                'name' => $name,
                'notes' => $source,
                'intervals' => $intervals,
                'enabled' => true,
            ]);
            $id = (string) $created['id'];
            if ($source !== '') {
                $refs->put($source, $id);
            }

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->hours->listSchedules() as $row) {
                if ((string) $row['id'] === $id) {
                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->hours->updateSchedule($id, [
                'name' => (string) ($snapshot['name'] ?? ''),
                'notes' => (string) ($snapshot['notes'] ?? ''),
                'intervals' => is_array($snapshot['intervals'] ?? null) ? $snapshot['intervals'] : [],
                'enabled' => !empty($snapshot['enabled']),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->hours->deleteSchedule($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
