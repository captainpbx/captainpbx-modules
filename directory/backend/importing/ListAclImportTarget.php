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
use CaptainPbx\Modules\Directory\Service\DirectoryListService;

final class ListAclImportTarget implements ImportTarget
{
    public function __construct(
        private readonly DirectoryListService $lists,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'list_acl';
    }

    public function dependsOn(): array
    {
        return ['contact_list'];
    }

    public function naturalKey(array $record): string
    {
        return 'acl:' . trim((string) ($record['list_id'] ?? $record['list_ref'] ?? ''))
            . ':' . strtolower(trim((string) ($record['subject_kind'] ?? 'all')))
            . ':' . trim((string) ($record['subject_id'] ?? $record['subject_ref'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            foreach ($this->factory->tenant('directory_list_acl', $tenant)->where([]) as $row) {
                $key = 'acl:' . (string) ($row['list_id'] ?? '') . ':' . (string) ($row['subject_kind'] ?? '') . ':' . (string) ($row['subject_id'] ?? '');
                if ($key === $naturalKey) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        $listId = $this->listId($record, $refs);
        if ($listId === null) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_list', 'list_ref');
        } elseif ($listId === 'pending') {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'waiting_on_list', 'list_ref');
        }
        $kind = strtolower(trim((string) ($record['subject_kind'] ?? 'all')));
        if (!in_array($kind, ['all', 'group', 'user'], true)) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'invalid_acl_subject', 'subject_kind');
        }
        if ($kind !== 'all') {
            $sid = $this->subjectId($record, $refs);
            if ($sid === null) {
                $issues[] = new ImportIssue(ImportIssue::WARNING, 'unresolved_acl_subject', 'subject_ref');
            }
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $listId = $this->listId($record, $refs);
            if ($listId === null || $listId === 'pending') {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $kind = strtolower(trim((string) ($record['subject_kind'] ?? 'all')));
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, $listId);
            }
            if ($kind === 'all') {
                $this->lists->setAcl($listId, ['acl' => []]);

                return new ImportOutcome(ImportOutcome::CREATED, $listId);
            }
            $sid = $this->subjectId($record, $refs);
            if ($sid === null || $sid === 'pending') {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $acl = $this->factory->tenant('directory_list_acl', $tenant);
            foreach ($acl->where(['list_id' => $listId, 'subject_kind' => $kind, 'subject_id' => $sid]) as $row) {
                if ($mode === ImportMode::CreateOnly) {
                    return new ImportOutcome(ImportOutcome::UNCHANGED, (string) $row['id']);
                }

                return new ImportOutcome(ImportOutcome::UNCHANGED, (string) $row['id']);
            }
            $id = $acl->insert([
                'list_id' => $listId,
                'subject_kind' => $kind,
                'subject_id' => $sid,
            ]);
            $this->factory->tenant('directory_lists', $tenant)->update($listId, ['visibility' => 'restricted']);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $row = $this->factory->tenant('directory_list_acl', $tenant)->find($id);
            if ($row !== null) {
                return $row;
            }
            $list = $this->factory->tenant('directory_lists', $tenant)->find($id);

            return $list !== null ? ['list_id' => $id, 'subject_kind' => 'all'] : [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            if (($snapshot['subject_kind'] ?? '') === 'all') {
                return;
            }
            if ($this->factory->tenant('directory_list_acl', $tenant)->find($id) !== null) {
                return;
            }
            if ($snapshot === []) {
                return;
            }
            $this->factory->tenant('directory_list_acl', $tenant)->insert([
                'list_id' => $snapshot['list_id'] ?? '',
                'subject_kind' => $snapshot['subject_kind'] ?? 'group',
                'subject_id' => $snapshot['subject_id'] ?? '',
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $acl = $this->factory->tenant('directory_list_acl', $tenant)->find($id);
            if ($acl !== null) {
                $this->factory->tenant('directory_list_acl', $tenant)->delete($id);

                return;
            }
            $list = $this->factory->tenant('directory_lists', $tenant)->find($id);
            if ($list !== null) {
                $this->lists->setAcl($id, ['acl' => []]);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function listId(array $record, ImportRefs $refs): ?string
    {
        $direct = trim((string) ($record['list_id'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $key = trim((string) ($record['list_ref'] ?? ''));
        if ($key === '') {
            return null;
        }

        return $refs->get($key);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function subjectId(array $record, ImportRefs $refs): ?string
    {
        $direct = trim((string) ($record['subject_id'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $key = trim((string) ($record['subject_ref'] ?? ''));
        if ($key === '') {
            return null;
        }

        return $refs->get($key);
    }
}
