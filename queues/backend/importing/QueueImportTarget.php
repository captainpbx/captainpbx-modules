<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\Queues\Service\QueueService;

final class QueueImportTarget implements ImportTarget
{
    public function __construct(
        private readonly QueueService $queues,
        private readonly DeferredLink $links,
        private readonly ReservedDialNumbers $reserved,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'queue';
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
        $number = str_starts_with($naturalKey, 'queue:') ? substr($naturalKey, 6) : '';

        return $this->tenants->run($tenant, function () use ($name, $number): ?ImportExisting {
            foreach ($this->queues->list() as $row) {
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
        $issues = [];
        if (!empty($record['dest_blocked']) && empty($record['operator_destination'])) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true]);
        }
        $number = trim((string) ($record['number'] ?? ''));
        $owner = $number !== '' ? $this->reserved->ownerOf($tenant, $number) : null;
        if ($owner !== null && $owner !== 'queue') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'number_conflict', 'number', ['number' => $number, 'owner' => $owner], ['picker' => true]);
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $number = trim((string) ($record['number'] ?? ''));
        if ($name === '' || $number === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $payload = $this->payload($tenant, $record, $refs);

        return $this->tenants->run($tenant, function () use ($payload, $mode, $record, $refs, $number, $name): ImportOutcome {
            foreach ($this->queues->list() as $row) {
                if ((string) ($row['number'] ?? '') === $number || strtolower((string) ($row['name'] ?? '')) === strtolower($name)) {
                    $id = (string) $row['id'];
                    $this->remember($refs, $record, $id);
                    if ($mode === ImportMode::CreateOnly) {
                        return new ImportOutcome(ImportOutcome::UNCHANGED, $id);
                    }
                    $this->queues->update($id, $payload);

                    return new ImportOutcome(ImportOutcome::UPDATED, $id);
                }
            }
            $created = $this->queues->create($payload);
            $id = (string) $created['id'];
            $this->remember($refs, $record, $id);

            return new ImportOutcome(ImportOutcome::CREATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if ($id === '') {
            return null;
        }
        $patch = [];
        $missing = false;
        foreach (['timeout', 'key'] as $which) {
            $ref = trim((string) ($record['dest_' . $which . '_ref'] ?? ($which === 'timeout' ? ($record['dest_ref'] ?? '') : '')));
            if ($ref === '') {
                continue;
            }
            $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref);
            if ($resolved === null) {
                $missing = true;
                continue;
            }
            $patch['dest_' . $which . '_type'] = $resolved['type'];
            $patch['dest_' . $which . '_id'] = $resolved['id'];
            $patch['dest_' . $which . '_arg'] = $resolved['arg'];
            if ($which === 'timeout' && !empty($record['failover_all'])) {
                // One failover destination covered timeout, queue full and nobody available.
                foreach (['full', 'empty'] as $also) {
                    $patch['dest_' . $also . '_type'] = $resolved['type'];
                    $patch['dest_' . $also . '_id'] = $resolved['id'];
                    $patch['dest_' . $also . '_arg'] = $resolved['arg'];
                }
            }
        }
        if (!empty($record['operator_destination'])) {
            $patch['dest_timeout_type'] = (string) ($record['destination_type'] ?? 'hangup');
            $patch['dest_timeout_id'] = (string) ($record['destination_id'] ?? '') ?: null;
            $missing = false;
        }
        if ($missing) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', [], ['picker' => true]);
        }
        if ($patch === []) {
            return null;
        }
        $patch['enabled'] = true;
        $this->tenants->run($tenant, function () use ($id, $patch): void {
            $this->queues->update($id, $patch);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->queues->list() as $row) {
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
            $this->queues->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->queues->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function payload(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $members = [];
        foreach ((array) ($record['members'] ?? []) as $member) {
            if (!is_array($member)) {
                continue;
            }
            $ext = trim((string) ($member['extension_id'] ?? ''));
            if ($ext === '') {
                $ref = trim((string) ($member['extension_ref'] ?? ''));
                $ext = $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';
            }
            if ($ext === '' || $ext === 'pending') {
                continue;
            }
            $members[] = [
                'extension_id' => $ext,
                'mode' => (string) ($member['mode'] ?? 'static'),
                'penalty' => (int) ($member['penalty'] ?? 0),
                'logged_in' => !empty($member['logged_in']),
            ];
        }
        $timeout = trim((string) ($record['dest_timeout_type'] ?? 'hangup'));
        $out = [
            'name' => trim((string) ($record['name'] ?? '')),
            'number' => trim((string) ($record['number'] ?? '')),
            'strategy' => (string) ($record['strategy'] ?? 'ringall'),
            'members' => $members,
            'max_wait' => (int) ($record['max_wait'] ?? 0),
            'dest_timeout_type' => $timeout !== '' ? $timeout : 'hangup',
            'dest_full_type' => !empty($record['failover_all']) && $timeout !== '' ? $timeout : 'hangup',
            'dest_empty_type' => !empty($record['failover_all']) && $timeout !== '' ? $timeout : 'hangup',
            'enabled' => empty($record['dest_timeout_deferred']) && empty($record['dest_key_deferred']),
        ];
        foreach (['weight', 'timeout', 'retry', 'wrapuptime', 'maxlen', 'joinempty', 'leavewhenempty', 'servicelevel', 'ringinuse', 'autopause', 'timeoutrestart', 'memberdelay', 'reportholdtime', 'penaltymemberslimit', 'exit_key', 'cid_prefix', 'ring_instead', 'recording', 'autopausebusy', 'autopauseunavail', 'autopausedelay', 'announce_frequency', 'min_announce_frequency', 'periodic_announce_frequency', 'announce_position_limit', 'announce_round_seconds', 'announce_holdtime', 'announce_position'] as $key) {
            if (array_key_exists($key, $record) && $record[$key] !== '') {
                $out[$key] = $record[$key];
            }
        }
        foreach (['announce_prompt_ref' => 'announce_prompt_id', 'agent_announce_prompt_ref' => 'agent_announce_prompt_id', 'moh_ref' => 'moh_class_id'] as $from => $to) {
            $ref = trim((string) ($record[$from] ?? ''));
            $found = $ref !== '' ? (string) ($refs->get($ref) ?? '') : '';
            if ($found !== '' && $found !== 'pending') {
                $out[$to] = $found;
            }
        }
        $keyRef = trim((string) ($record['dest_key_ref'] ?? ''));
        if ($keyRef !== '') {
            $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($keyRef), $keyRef);
            if ($resolved !== null) {
                $out['dest_key_type'] = $resolved['type'];
                $out['dest_key_id'] = $resolved['id'];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
        $number = trim((string) ($record['number'] ?? ''));
        if ($number !== '') {
            $refs->put('queue:' . $number, $id);
        }
    }

    private function typeFor(string $ref): string
    {
        return match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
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
