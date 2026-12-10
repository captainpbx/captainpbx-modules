<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;

final class AnnouncementImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly DeferredLink $links,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'announcement';
    }

    public function dependsOn(): array
    {
        return ['prompt'];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            return $source;
        }

        return 'name:' . strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $name = str_starts_with($naturalKey, 'name:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($tenant, $name): ?ImportExisting {
            foreach ($this->factory->tenant('announcements', $tenant)->all() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $prompt = $refs->get(trim((string) ($record['prompt_ref'] ?? '')));
        if ($prompt === null || $prompt === '') {
            return [new ImportIssue(ImportIssue::WARNING, 'sound_missing', 'prompt_ref')];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $promptId = $refs->get(trim((string) ($record['prompt_ref'] ?? ''))) ?? '';
        if ($promptId === '' || $promptId === 'pending') {
            $promptId = trim((string) ($record['prompt_id'] ?? ''));
        }
        if ($name === '' || $promptId === '' || $promptId === 'pending') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($tenant, $record, $name, $promptId, $mode): ImportOutcome {
            $table = $this->factory->tenant('announcements', $tenant);
            foreach ($table->all() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $id = $table->insert([
                'name' => $name,
                'prompt_id' => $promptId,
                'destination_type' => 'hangup',
                'destination_id' => null,
                'destination_arg' => null,
                'allow_skip' => !empty($record['allow_skip']) ? 1 : 0,
                'return_to_ivr' => 0,
                'no_answer' => 0,
                'enabled' => 1,
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if ($id === '') {
            return null;
        }
        if (!empty($record['operator_destination'])) {
            $this->tenants->run($tenant, function () use ($tenant, $id, $record): void {
                $this->factory->tenant('announcements', $tenant)->update($id, [
                    'destination_type' => (string) ($record['destination_type'] ?? 'hangup'),
                    'destination_id' => trim((string) ($record['destination_id'] ?? '')) ?: null,
                ]);
            });

            return null;
        }
        if (!empty($record['dest_blocked'])) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true]);
        }
        $ref = trim((string) ($record['dest_ref'] ?? ''));
        if ($ref === '') {
            return null;
        }
        $type = match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
            str_starts_with($ref, 'queue:') => 'queue',
            str_starts_with($ref, 'ivr:') => 'ivr',
            str_starts_with($ref, 'conference:') => 'conference',
            str_starts_with($ref, 'page:') => 'page',
            str_starts_with($ref, 'profile:') => 'businesshours',
            str_starts_with($ref, 'parking:') => 'parking',
            default => 'hangup',
        };
        $resolved = $this->links->resolve($tenant, $refs, $type, $ref, (string) ($record['destination_arg'] ?? ''));
        if ($resolved === null) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', ['ref' => $ref], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($tenant, $id, $resolved): void {
            $this->factory->tenant('announcements', $tenant)->update($id, [
                'destination_type' => $resolved['type'],
                'destination_id' => $resolved['id'],
                'destination_arg' => $resolved['arg'],
            ]);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('announcements', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $fields = [];
            foreach (['name', 'prompt_id', 'destination_type', 'allow_skip', 'enabled'] as $key) {
                if (array_key_exists($key, $snapshot)) {
                    $fields[$key] = $snapshot[$key];
                }
            }
            if ($fields !== []) {
                $this->factory->tenant('announcements', $tenant)->update($id, $fields);
            }
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $table = $this->factory->tenant('announcements', $tenant);
            if ($table->find($id) !== null) {
                $table->delete($id);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
