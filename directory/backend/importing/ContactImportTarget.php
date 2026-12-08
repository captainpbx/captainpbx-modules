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
use CaptainPbx\Modules\Directory\Service\DirectoryContactService;

final class ContactImportTarget implements ImportTarget
{
    public function __construct(
        private readonly DirectoryContactService $contacts,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'contact';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        return 'contact:'
            . strtolower(trim((string) ($record['kind'] ?? 'external')))
            . ':' . mb_strtolower(trim((string) ($record['name'] ?? '')))
            . ':' . trim((string) ($record['primary_number'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            foreach ($this->factory->tenant('directory_contacts', $tenant)->where([]) as $row) {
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
        $kind = strtolower(trim((string) ($record['kind'] ?? 'external')));
        if (!in_array($kind, ['external', 'private'], true)) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'invalid_contact_kind', 'kind');
        }
        if (trim((string) ($record['name'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_name', 'name');
        }
        if (trim((string) ($record['primary_number'] ?? '')) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_number', 'primary_number');
        }
        if ($kind === 'private') {
            $owner = $this->resolveUser($record, $refs);
            if ($owner === null) {
                $issues[] = new ImportIssue(
                    ImportIssue::BLOCKER,
                    'owner_not_imported',
                    'owner_ref',
                    [],
                    ['choices' => ['reassign', 'skip']],
                );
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
                $existing = $this->match($tenant, $record, $refs);

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->match($tenant, $record, $refs);
            $payload = $this->payload($record, $refs);
            if ($existing === null) {
                $created = $this->contacts->create($payload);
                $id = $this->idFromRef((string) ($created['ref'] ?? $created['id'] ?? ''));
                $this->assignOwner($tenant, $id, $payload);

                return new ImportOutcome(ImportOutcome::CREATED, $id);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $patch = $payload;
            if ($mode === ImportMode::MergeEmpty) {
                foreach ($patch as $k => $v) {
                    $cur = $existing->values[$k] ?? null;
                    if ($cur !== null && $cur !== '') {
                        unset($patch[$k]);
                    }
                }
            }
            if ($patch !== []) {
                $this->contacts->update(ContactRef::encode(ContactRef::KIND_CONTACT, $existing->id), $patch);
                $this->assignOwner($tenant, $existing->id, $payload);
            }

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('directory_contacts', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->contacts->update(ContactRef::encode(ContactRef::KIND_CONTACT, $id), [
                'name' => $snapshot['name'] ?? '',
                'primary_number' => $snapshot['primary_number'] ?? '',
                'secondary_number' => $snapshot['secondary_number'] ?? null,
                'email' => $snapshot['email'] ?? null,
                'organization' => $snapshot['organization'] ?? null,
                'notes' => $snapshot['notes'] ?? null,
                'team_id' => $snapshot['team_id'] ?? null,
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->contacts->delete(ContactRef::encode(ContactRef::KIND_CONTACT, $id));
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function match(TenantContext $tenant, array $record, ImportRefs $refs): ?ImportExisting
    {
        $direct = $this->findExisting($tenant, $this->naturalKey($record));
        if ($direct !== null) {
            return $direct;
        }
        $kind = strtolower(trim((string) ($record['kind'] ?? 'external')));
        $name = mb_strtolower(trim((string) ($record['name'] ?? '')));
        $number = trim((string) ($record['primary_number'] ?? ''));
        $owner = $kind === 'private' ? $this->resolveUser($record, $refs) : null;
        if ($owner === 'pending') {
            $owner = null;
        }
        foreach ($this->factory->tenant('directory_contacts', $tenant)->where(['primary_number' => $number]) as $row) {
            if (mb_strtolower((string) ($row['name'] ?? '')) !== $name) {
                continue;
            }
            if ((string) ($row['kind'] ?? '') !== $kind) {
                continue;
            }
            if ($kind === 'private' && (string) ($row['owner_user_id'] ?? '') !== (string) $owner) {
                continue;
            }

            return new ImportExisting((string) $row['id'], $row);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function payload(array $record, ImportRefs $refs): array
    {
        $kind = strtolower(trim((string) ($record['kind'] ?? 'external')));
        $notes = trim((string) ($record['notes'] ?? ''));
        if (strlen($notes) > 255) {
            $notes = substr($notes, 0, 255);
        }
        $out = [
            'kind' => $kind === 'private' ? 'private' : 'external',
            'name' => trim((string) ($record['name'] ?? '')),
            'primary_number' => trim((string) ($record['primary_number'] ?? '')),
            'secondary_number' => trim((string) ($record['secondary_number'] ?? '')) ?: null,
            'email' => trim((string) ($record['email'] ?? '')) ?: null,
            'organization' => trim((string) ($record['organization'] ?? '')) ?: null,
            'notes' => $notes !== '' ? $notes : null,
        ];
        $team = $refs->get((string) ($record['team_ref'] ?? ''));
        if ($team !== null && $team !== 'pending' && $kind !== 'private') {
            $out['team_id'] = $team;
        }
        $owner = $this->resolveUser($record, $refs);
        if (is_string($owner) && $owner !== 'pending') {
            $out['owner_user_id'] = $owner;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function resolveUser(array $record, ImportRefs $refs): ?string
    {
        $explicit = trim((string) ($record['owner_user_id'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $key = trim((string) ($record['owner_ref'] ?? $record['person_ref'] ?? ''));
        if ($key === '') {
            return null;
        }
        $id = $refs->get($key);

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assignOwner(TenantContext $tenant, string $id, array $payload): void
    {
        $owner = trim((string) ($payload['owner_user_id'] ?? ''));
        if ($owner === '' || ($payload['kind'] ?? '') !== 'private') {
            return;
        }
        $this->factory->tenant('directory_contacts', $tenant)->update($id, ['owner_user_id' => $owner]);
    }

    private function idFromRef(string $ref): string
    {
        if (str_contains($ref, ':')) {
            return ContactRef::parse($ref)['id'];
        }

        return $ref;
    }
}
