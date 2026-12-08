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
use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\Modules\Directory\Service\ContactRef;

final class FavoriteImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'favorite';
    }

    public function dependsOn(): array
    {
        return ['contact'];
    }

    public function naturalKey(array $record): string
    {
        return 'fav:' . trim((string) ($record['user_id'] ?? $record['person_ref'] ?? ''))
            . ':' . strtolower(trim((string) ($record['ref_kind'] ?? '')))
            . ':' . trim((string) ($record['ref_id'] ?? $record['ref_key'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            foreach ($this->factory->tenant('directory_favorites', $tenant)->where([]) as $row) {
                $key = 'fav:' . (string) ($row['user_id'] ?? '') . ':' . (string) ($row['ref_kind'] ?? '') . ':' . (string) ($row['ref_id'] ?? '');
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
        $userId = $this->userId($record, $refs);
        if ($userId === null) {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'unresolved_favorite_person', 'person_ref');
        } elseif ($userId === 'pending') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'waiting_on_person', 'person_ref', ['person' => (string) ($record['person_ref'] ?? '')]);
        }
        $kind = strtolower(trim((string) ($record['ref_kind'] ?? '')));
        if (!in_array($kind, [ContactRef::KIND_EXTENSION, ContactRef::KIND_CONTACT], true)) {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'unresolved_favorite_ref', 'ref_kind');
        }
        $refId = $this->refId($record, $refs);
        if ($refId === null) {
            $issues[] = new ImportIssue(ImportIssue::WARNING, 'unresolved_favorite_ref', 'ref_key');
        }
        if (is_string($userId) && $userId !== 'pending') {
            $n = 0;
            foreach ($this->factory->tenant('directory_favorites', $tenant)->where(['user_id' => $userId]) as $_) {
                $n++;
            }
            if ($n >= Module::FAVORITES_HARD) {
                $issues[] = new ImportIssue(ImportIssue::WARNING, 'favorites_cap', 'sort_order', ['max' => Module::FAVORITES_HARD]);
            }
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $userId = $this->userId($record, $refs);
            $refId = $this->refId($record, $refs);
            $kind = strtolower(trim((string) ($record['ref_kind'] ?? '')));
            if ($userId === null || $userId === 'pending' || $refId === null || $refId === 'pending') {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $fav = $this->factory->tenant('directory_favorites', $tenant);
            foreach ($fav->where(['user_id' => $userId, 'ref_kind' => $kind, 'ref_id' => $refId]) as $row) {
                if ($mode === ImportMode::CreateOnly) {
                    return new ImportOutcome(ImportOutcome::UNCHANGED, (string) $row['id']);
                }
                $fav->update((string) $row['id'], ['sort_order' => (int) ($record['sort_order'] ?? $row['sort_order'])]);

                return new ImportOutcome(ImportOutcome::UPDATED, (string) $row['id']);
            }
            $n = 0;
            foreach ($fav->where(['user_id' => $userId]) as $_) {
                $n++;
            }
            if ($n >= Module::FAVORITES_HARD) {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $id = $fav->insert([
                'user_id' => $userId,
                'ref_kind' => $kind,
                'ref_id' => $refId,
                'sort_order' => (int) ($record['sort_order'] ?? $n + 1),
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('directory_favorites', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            if ($snapshot === []) {
                return;
            }
            $fav = $this->factory->tenant('directory_favorites', $tenant);
            $patch = [
                'user_id' => $snapshot['user_id'] ?? '',
                'ref_kind' => $snapshot['ref_kind'] ?? ContactRef::KIND_CONTACT,
                'ref_id' => $snapshot['ref_id'] ?? '',
                'sort_order' => (int) ($snapshot['sort_order'] ?? 0),
            ];
            if ($fav->find($id) !== null) {
                $fav->update($id, $patch);

                return;
            }
            $fav->insert(['id' => $id] + $patch);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            if ($this->factory->tenant('directory_favorites', $tenant)->find($id) !== null) {
                $this->factory->tenant('directory_favorites', $tenant)->delete($id);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     */
    private function userId(array $record, ImportRefs $refs): ?string
    {
        $direct = trim((string) ($record['user_id'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $key = trim((string) ($record['person_ref'] ?? ''));
        if ($key === '') {
            return null;
        }

        return $refs->get($key);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function refId(array $record, ImportRefs $refs): ?string
    {
        $direct = trim((string) ($record['ref_id'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $key = trim((string) ($record['ref_key'] ?? ''));
        if ($key === '') {
            return null;
        }

        return $refs->get($key);
    }
}
