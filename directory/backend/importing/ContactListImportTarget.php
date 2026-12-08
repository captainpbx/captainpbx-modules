<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Directory\Service\ContactRef;
use CaptainPbx\Modules\Directory\Service\DirectoryListService;

final class ContactListImportTarget implements ImportTarget
{
    public function __construct(
        private readonly DirectoryListService $lists,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'contact_list';
    }

    public function dependsOn(): array
    {
        return ['contact'];
    }

    public function naturalKey(array $record): string
    {
        $type = strtolower(trim((string) ($record['list_type'] ?? 'shared')));
        if ($type === 'office_starter' || $type === 'team_starter') {
            $type = 'favorites_template';
        }

        return 'list:' . $type . ':' . mb_strtolower(trim((string) ($record['name'] ?? '')));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            foreach ($this->factory->tenant('directory_lists', $tenant)->where([]) as $row) {
                if ($this->naturalKey($row) === $naturalKey) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if (trim((string) ($record['name'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_name', 'name');
        }
        $type = strtolower(trim((string) ($record['list_type'] ?? 'shared')));
        if (!in_array($type, ['shared', 'private', 'favorites_template', 'office_starter', 'team_starter'], true)) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'invalid_list_type', 'list_type');
        }
        if ($type === 'private') {
            $owner = $this->ownerId($record, $refs);
            if ($owner === null) {
                $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'owner_not_imported', 'owner_ref', [], ['choices' => ['reassign', 'skip']]);
            } elseif ($owner === 'pending') {
                $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'waiting_on_person', 'owner_ref');
            }
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            $payload = [
                'name' => trim((string) $record['name']),
                'description' => trim((string) ($record['description'] ?? '')),
                'list_type' => strtolower(trim((string) ($record['list_type'] ?? 'shared'))),
                'visibility' => strtolower(trim((string) ($record['visibility'] ?? 'all'))),
                'is_starter' => !empty($record['is_starter']),
                'starter_kind' => (string) ($record['starter_kind'] ?? ''),
            ];
            $team = $refs->get((string) ($record['team_ref'] ?? ''));
            if ($team !== null && $team !== 'pending') {
                $payload['team_id'] = $team;
            }
            if ($existing === null) {
                $created = $this->lists->create($payload);
                $id = (string) $created['id'];
                $this->assignOwner($tenant, $id, $record, $refs);
                $this->syncMembers($id, $record, $refs);

                return new ImportOutcome(ImportOutcome::CREATED, $id);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $this->lists->update($existing->id, $payload);
            $this->assignOwner($tenant, $existing->id, $record, $refs);
            $this->syncMembers($existing->id, $record, $refs);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $row = $this->factory->tenant('directory_lists', $tenant)->find($id) ?? [];
            $members = [];
            foreach ($this->factory->tenant('directory_list_members', $tenant)->where(['list_id' => $id]) as $m) {
                $members[] = $m;
            }
            $row['_members'] = $members;

            return $row;
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->lists->update($id, [
                'name' => $snapshot['name'] ?? '',
                'description' => $snapshot['description'] ?? '',
                'visibility' => $snapshot['visibility'] ?? 'all',
                'is_starter' => !empty($snapshot['is_starter']),
                'team_id' => $snapshot['team_id'] ?? null,
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->lists->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function assignOwner(TenantContext $tenant, string $id, array $record, ImportRefs $refs): void
    {
        $owner = $this->ownerId($record, $refs);
        if (!is_string($owner) || $owner === 'pending') {
            return;
        }
        if (strtolower((string) ($record['list_type'] ?? '')) !== 'private') {
            return;
        }
        $this->factory->tenant('directory_lists', $tenant)->update($id, ['owner_user_id' => $owner]);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function syncMembers(string $id, array $record, ImportRefs $refs): void
    {
        $keys = $record['member_keys'] ?? [];
        if (!is_array($keys) || $keys === []) {
            return;
        }
        $kind = (string) ($record['member_kind'] ?? ContactRef::KIND_CONTACT);
        $encoded = [];
        foreach ($keys as $key) {
            $cid = $refs->get((string) $key);
            if ($cid === null || $cid === 'pending') {
                continue;
            }
            $encoded[] = ContactRef::encode($kind, $cid);
        }
        if ($encoded === []) {
            return;
        }
        $this->lists->addMembers($id, ['refs' => $encoded]);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function ownerId(array $record, ImportRefs $refs): ?string
    {
        $explicit = trim((string) ($record['owner_user_id'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $key = trim((string) ($record['owner_ref'] ?? ''));
        if ($key === '') {
            return null;
        }

        return $refs->get($key);
    }
}
