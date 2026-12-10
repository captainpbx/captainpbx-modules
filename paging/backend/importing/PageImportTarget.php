<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\Paging\Service\PagingService;

final class PageImportTarget implements ImportTarget
{
    public function __construct(
        private readonly PagingService $pages,
        private readonly ReservedDialNumbers $reserved,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'page';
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
        $ext = str_starts_with($naturalKey, 'page:') ? substr($naturalKey, 5) : '';

        return $this->tenants->run($tenant, function () use ($name, $ext): ?ImportExisting {
            foreach ($this->pages->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($ext !== '' && (string) ($row['extension'] ?? '') === $ext) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $number = trim((string) ($record['extension'] ?? ''));
        $owner = $number !== '' ? $this->reserved->ownerOf($tenant, $number) : null;
        if ($owner !== null && $owner !== 'page') {
            return [new ImportIssue(ImportIssue::BLOCKER, 'number_conflict', 'extension', ['number' => $number, 'owner' => $owner], ['picker' => true])];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $extension = trim((string) ($record['extension'] ?? ''));
        $members = [];
        foreach ((array) ($record['member_ids'] ?? []) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $members[] = $id;
            }
        }
        foreach ((array) ($record['member_refs'] ?? []) as $ref) {
            $id = $refs->get(trim((string) $ref)) ?? '';
            if ($id !== '' && $id !== 'pending') {
                $members[] = $id;
            }
        }
        $members = array_values(array_unique($members));
        if ($name === '' || $extension === '' || $members === []) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $busy = (string) ($record['busy_mode'] ?? 'skip');
        if (!in_array($busy, ['skip', 'force'], true)) {
            $busy = 'skip';
        }
        $payload = [
            'name' => $name,
            'extension' => $extension,
            'duplex' => !empty($record['duplex']),
            'busy_mode' => $busy,
            'member_ids' => $members,
            'enabled' => !array_key_exists('enabled', $record) || !empty($record['enabled']),
        ];

        return $this->tenants->run($tenant, function () use ($payload, $mode, $record, $refs, $extension, $name): ImportOutcome {
            foreach ($this->pages->list() as $row) {
                if ((string) ($row['extension'] ?? '') === $extension || strtolower((string) ($row['name'] ?? '')) === strtolower($name)) {
                    $id = (string) $row['id'];
                    $this->remember($refs, $record, $id, $extension);
                    if ($mode === ImportMode::CreateOnly) {
                        return new ImportOutcome(ImportOutcome::UNCHANGED, $id);
                    }
                    $this->pages->update($id, $payload);

                    return new ImportOutcome(ImportOutcome::UPDATED, $id);
                }
            }
            $created = $this->pages->create($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id, $extension);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->pages->list() as $row) {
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
            $this->pages->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->pages->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id, string $extension): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
        if ($extension !== '') {
            $refs->put('page:' . $extension, $id);
        }
    }
}
