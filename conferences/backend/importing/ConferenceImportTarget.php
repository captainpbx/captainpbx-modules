<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\Conferences\Service\ConferenceService;

final class ConferenceImportTarget implements ImportTarget
{
    public function __construct(
        private readonly ConferenceService $rooms,
        private readonly ReservedDialNumbers $reserved,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'conference';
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
        $number = str_starts_with($naturalKey, 'conference:') ? substr($naturalKey, 11) : '';

        return $this->tenants->run($tenant, function () use ($name, $number): ?ImportExisting {
            foreach ($this->rooms->listRooms() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($number !== '' && (string) ($row['number'] ?? '') === $number) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $number = trim((string) ($record['number'] ?? ''));
        $owner = $number !== '' ? $this->reserved->ownerOf($tenant, $number) : null;
        if ($owner !== null && $owner !== 'conference') {
            return [new ImportIssue(ImportIssue::BLOCKER, 'number_conflict', 'number', ['number' => $number, 'owner' => $owner], ['picker' => true])];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $number = preg_replace('/\D/', '', (string) ($record['number'] ?? '')) ?? '';
        if ($name === '' || strlen($number) < 2) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $user = preg_replace('/\D/', '', (string) ($record['user_pin'] ?? '')) ?? '';
        $admin = preg_replace('/\D/', '', (string) ($record['admin_pin'] ?? '')) ?? '';
        if ($admin !== '' && $admin === $user) {
            $admin = '';
        }
        $leader = !empty($record['leader_wait']) && $admin !== '';
        $payload = [
            'name' => $name,
            'number' => $number,
            'user_pin' => $user,
            'admin_pin' => $admin,
            'leader_wait' => $leader,
            'quiet' => !empty($record['quiet']),
            'record_mix' => !empty($record['record_mix']),
            'end_when_leader_leaves' => !empty($record['end_when_leader_leaves']),
            'announce_user_count' => !empty($record['announce_user_count']),
            'announce_join_leave' => !empty($record['announce_join_leave']),
            'allow_menu' => !array_key_exists('allow_menu', $record) || !empty($record['allow_menu']),
            'mute_on_join' => !empty($record['mute_on_join']),
            'max_users' => (int) ($record['max_users'] ?? 0),
            'enabled' => !array_key_exists('enabled', $record) || !empty($record['enabled']),
            'dest_closed_type' => 'hangup',
        ];
        $prompt = trim((string) ($record['join_prompt_ref'] ?? ''));
        $promptId = $prompt !== '' ? (string) ($refs->get($prompt) ?? '') : '';
        if ($promptId !== '' && $promptId !== 'pending') {
            $payload['join_prompt_id'] = $promptId;
        }

        return $this->tenants->run($tenant, function () use ($payload, $mode, $record, $refs, $number, $name): ImportOutcome {
            foreach ($this->rooms->listRooms() as $row) {
                if ((string) ($row['number'] ?? '') === $number || strtolower((string) ($row['name'] ?? '')) === strtolower($name)) {
                    $id = (string) $row['id'];
                    $this->remember($refs, $record, $id, $number);
                    if ($mode === ImportMode::CreateOnly) {
                        return new ImportOutcome(ImportOutcome::UNCHANGED, $id);
                    }
                    $this->rooms->updateRoom($id, $payload);

                    return new ImportOutcome(ImportOutcome::UPDATED, $id);
                }
            }
            $created = $this->rooms->createRoom($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id, $number);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->rooms->listRooms() as $row) {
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
            $this->rooms->updateRoom($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->rooms->deleteRoom($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id, string $number): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
        if ($number !== '') {
            $refs->put('conference:' . $number, $id);
        }
    }
}
