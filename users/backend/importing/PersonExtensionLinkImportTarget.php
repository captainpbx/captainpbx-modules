<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Users\Service\UserService;

final class PersonExtensionLinkImportTarget implements ImportTarget
{
    public function __construct(
        private readonly UserService $users,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'person_extension_link';
    }

    public function dependsOn(): array
    {
        return ['person', 'extension'];
    }

    public function naturalKey(array $record): string
    {
        return 'link:' . trim((string) ($record['user_id'] ?? '')) . ':' . trim((string) ($record['extension_id'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $raw = preg_replace('/^link:/', '', $naturalKey) ?? '';
            $parts = explode(':', $raw, 2);
            if (count($parts) === 2) {
                foreach ($this->factory->tenant('users_user_extensions', $tenant)->where([
                    'user_id' => $parts[0],
                    'extension_id' => $parts[1],
                ]) as $row) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if ($this->userId($record, $refs) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_person', 'user_id');
        }
        if ($this->extensionId($record, $refs) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_extension', 'extension_id');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $record['user_id'] = $this->userId($record, $refs);
            $record['extension_id'] = $this->extensionId($record, $refs);
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing !== null) {
                if ($mode === ImportMode::CreateOnly) {
                    return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
                }
                $this->users->assignExtension($record['user_id'], [
                    'extension_id' => $record['extension_id'],
                    'relation' => (string) ($record['relation'] ?? 'owner'),
                ]);

                return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
            }
            $this->users->assignExtension($record['user_id'], [
                'extension_id' => $record['extension_id'],
                'relation' => (string) ($record['relation'] ?? 'owner'),
            ]);
            $created = $this->findExisting($tenant, $this->naturalKey($record));

            return new ImportOutcome(ImportOutcome::CREATED, $created->id ?? '');
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('users_user_extensions', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($snapshot): void {
            $this->users->assignExtension((string) ($snapshot['user_id'] ?? ''), [
                'extension_id' => (string) ($snapshot['extension_id'] ?? ''),
                'relation' => (string) ($snapshot['relation'] ?? 'owner'),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('users_user_extensions', $tenant)->find($id);
            if ($row === null) {
                return;
            }
            $this->users->unassignExtension((string) $row['user_id'], (string) $row['extension_id']);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function userId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['user_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        return (string) ($refs->get(trim((string) ($record['person_ref'] ?? ''))) ?? '');
    }

    /**
     * @param array<string, mixed> $record
     */
    private function extensionId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['extension_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        return (string) ($refs->get(trim((string) ($record['extension_ref'] ?? ''))) ?? '');
    }
}
