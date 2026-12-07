<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Groups\Service\GroupService;

final class TeamMemberImportTarget implements ImportTarget
{
    public function __construct(
        private readonly GroupService $groups,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'team_member';
    }

    public function dependsOn(): array
    {
        return ['team', 'person'];
    }

    public function naturalKey(array $record): string
    {
        return 'member:' . trim((string) ($record['group_id'] ?? '')) . ':' . trim((string) ($record['user_id'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $raw = preg_replace('/^member:/', '', $naturalKey) ?? '';
            $parts = explode(':', $raw, 2);
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                foreach ($this->factory->tenant('groups_memberships', $tenant)->where([
                    'group_id' => $parts[0],
                    'user_id' => $parts[1],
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
        $groupId = $this->groupId($record, $refs);
        $userId = $this->userId($record, $refs);
        if ($groupId === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_team', 'group_id');
        }
        if ($userId === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_person', 'user_id');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $record['group_id'] = $this->groupId($record, $refs);
            $record['user_id'] = $this->userId($record, $refs);
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing !== null) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $this->groups->addMember($record['group_id'], ['user_id' => $record['user_id']]);
            $created = $this->findExisting($tenant, $this->naturalKey($record));

            return new ImportOutcome(ImportOutcome::CREATED, $created->id ?? '');
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('groups_memberships', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $table = $this->factory->tenant('groups_memberships', $tenant);
            if ($table->find($id) !== null) {
                return;
            }
            $table->insert([
                'id' => $id,
                'group_id' => (string) ($snapshot['group_id'] ?? ''),
                'user_id' => (string) ($snapshot['user_id'] ?? ''),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('groups_memberships', $tenant)->find($id);
            if ($row === null) {
                return;
            }
            $this->groups->removeMember((string) $row['group_id'], (string) $row['user_id']);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function groupId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['group_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }
        $ref = trim((string) ($record['team_ref'] ?? ''));

        return $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';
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
        $ref = trim((string) ($record['person_ref'] ?? ''));

        return $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';
    }
}
