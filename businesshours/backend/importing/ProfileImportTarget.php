<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\BusinessHours\Service\BusinessHoursService;

final class ProfileImportTarget implements ImportTarget
{
    public function __construct(
        private readonly BusinessHoursService $hours,
        private readonly DeferredLink $links,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'businesshours_profile';
    }

    public function dependsOn(): array
    {
        return ['businesshours_schedule'];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));

        return $source !== '' ? $source : 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($name): ?ImportExisting {
            foreach ($this->hours->listProfiles() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (!empty($record['operator_destination'])) {
            return [];
        }
        if (!empty($record['open_destination_blocked']) || !empty($record['closed_destination_blocked']) || !empty($record['dest_blocked'])) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true])];
        }
        $schedule = trim((string) ($record['schedule_id'] ?? ''));
        $ref = trim((string) ($record['schedule_ref'] ?? ''));
        $resolved = $ref === '' ? 'pending' : $refs->get($ref);
        if ($schedule === '' && $ref !== '' && ($resolved === null || $resolved === '')) {
            return [new ImportIssue(
                ImportIssue::BLOCKER,
                'missing_extension',
                'schedule_ref',
                ['kind' => 'hours profile', 'ref' => $ref, 'code' => 'missing_extension'],
                ['picker' => true, 'choices' => ['skip']],
            )];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $schedule = $this->scheduleId($record, $refs);
        if ($name === '' || $schedule === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $payload = $this->payload($record, $schedule);

        return $this->tenants->run($tenant, function () use ($name, $payload, $mode, $record, $refs): ImportOutcome {
            foreach ($this->hours->listProfiles() as $row) {
                if (strtolower((string) ($row['name'] ?? '')) === strtolower($name)) {
                    $id = (string) $row['id'];
                    $this->remember($refs, $record, $id);
                    if ($mode !== ImportMode::CreateOnly) {
                        $this->hours->updateProfile($id, $payload);
                    }

                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        $id,
                    );
                }
            }
            $created = $this->hours->createProfile($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if ($id === '') {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', [], ['picker' => true]);
        }
        if (!empty($record['operator_destination'])) {
            $this->tenants->run($tenant, function () use ($id, $record): void {
                $this->hours->updateProfile($id, [
                    'open_destination_type' => (string) ($record['destination_type'] ?? 'hangup'),
                    'open_destination_id' => (string) ($record['destination_id'] ?? ''),
                    'closed_destination_type' => (string) ($record['destination_type'] ?? 'hangup'),
                    'closed_destination_id' => (string) ($record['destination_id'] ?? ''),
                    'enabled' => true,
                ]);
            });

            return null;
        }
        $openRef = trim((string) ($record['open_destination_ref'] ?? ''));
        $closedRef = trim((string) ($record['closed_destination_ref'] ?? ''));
        if ($openRef === '' && $closedRef === '') {
            return null;
        }
        $openType = $openRef !== '' ? $this->typeFor($openRef) : (string) ($record['open_destination_type'] ?? 'hangup');
        $closedType = $closedRef !== '' ? $this->typeFor($closedRef) : (string) ($record['closed_destination_type'] ?? 'hangup');
        $open = $openRef === '' ? ['type' => 'hangup', 'id' => null, 'arg' => null] : $this->links->resolve($tenant, $refs, $openType, $openRef);
        $closed = $closedRef === '' ? ['type' => 'hangup', 'id' => null, 'arg' => null] : $this->links->resolve($tenant, $refs, $closedType, $closedRef);
        if ($open === null || $closed === null) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', [], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($id, $open, $closed): void {
            $this->hours->updateProfile($id, [
                'open_destination_type' => $open['type'],
                'open_destination_id' => $open['id'],
                'open_destination_arg' => $open['arg'],
                'closed_destination_type' => $closed['type'],
                'closed_destination_id' => $closed['id'],
                'closed_destination_arg' => $closed['arg'],
                'enabled' => true,
            ]);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->hours->listProfiles() as $row) {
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
            $this->hours->updateProfile($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->hours->deleteProfile($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /** @param array<string, mixed> $record */
    private function scheduleId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['schedule_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }
        $ref = trim((string) ($record['schedule_ref'] ?? ''));
        $resolved = $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';

        return $resolved !== '' && $resolved !== 'pending' ? $resolved : '';
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function payload(array $record, string $schedule): array
    {
        $openType = trim((string) ($record['open_destination_type'] ?? 'hangup'));
        $closedType = trim((string) ($record['closed_destination_type'] ?? 'hangup'));

        return [
            'name' => trim((string) ($record['name'] ?? '')),
            'schedule_id' => $schedule,
            'timezone' => trim((string) ($record['timezone'] ?? '')),
            'code' => trim((string) ($record['code'] ?? '')),
            'open_destination_type' => $openType !== '' ? $openType : 'hangup',
            'open_destination_id' => null,
            'closed_destination_type' => $closedType !== '' ? $closedType : 'hangup',
            'closed_destination_id' => null,
            'enabled' => !array_key_exists('enabled', $record) || !empty($record['enabled']),
        ];
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
    }

    private function typeFor(string $ref): string
    {
        return match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
            str_starts_with($ref, 'queue:') => 'queue',
            str_starts_with($ref, 'ivr:') => 'ivr',
            str_starts_with($ref, 'conference:') => 'conference',
            str_starts_with($ref, 'page:') => 'page',
            str_starts_with($ref, 'announcement:') => 'announcement',
            str_starts_with($ref, 'profile:') => 'businesshours',
            str_starts_with($ref, 'parking:') => 'parking',
            default => 'hangup',
        };
    }
}
