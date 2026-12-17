<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Trunks\Service\TrunkService;

final class TrunkImportTarget implements ImportTarget
{
    public function __construct(
        private readonly TrunkService $trunks,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'trunk';
    }

    public function dependsOn(): array
    {
        return [];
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

        return $this->tenants->run($tenant, function () use ($name): ?ImportExisting {
            foreach ($this->trunks->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if (trim((string) ($record['host'] ?? '')) === '' && (string) ($record['registration'] ?? '') !== 'receive') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'trunk_host_missing', 'host');
        }
        // A trunk known by its address has no login, so there is nothing to ask for.
        $needsLogin = (string) ($record['auth_mode'] ?? 'outbound') !== 'none';
        if ($needsLogin && (trim((string) ($record['username'] ?? '')) === '' || trim((string) ($record['secret'] ?? '')) === '')) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'trunk_secret_missing', 'secret');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        $host = trim((string) ($record['host'] ?? ''));
        if ($name === '' || ($host === '' && (string) ($record['registration'] ?? '') !== 'receive')) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($record, $name, $host, $mode): ImportOutcome {
            foreach ($this->trunks->list() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $prefix = trim((string) ($record['dial_prefix'] ?? ''));
            $created = $this->trunks->create([
                'name' => $name,
                'host' => $host,
                'port' => (int) ($record['port'] ?? 5060),
                'transport' => (string) ($record['transport'] ?? 'udp'),
                'username' => (string) ($record['username'] ?? ''),
                'auth_username' => (string) ($record['auth_username'] ?? $record['username'] ?? ''),
                'secret' => (string) ($record['secret'] ?? ''),
                'from_user' => (string) ($record['from_user'] ?? ''),
                'from_domain' => (string) ($record['from_domain'] ?? ''),
                'contact_user' => (string) ($record['contact_user'] ?? ''),
                'outbound_cid' => (string) ($record['outbound_cid'] ?? ''),
                'callerid_as_received' => !empty($record['callerid_as_received']),
                'max_channels' => (int) ($record['max_channels'] ?? 0),
                'codecs' => (string) ($record['codecs'] ?? 'ulaw,alaw'),
                'dtmf_mode' => (string) ($record['dtmf_mode'] ?? 'rfc4733'),
                'qualify_frequency' => (int) ($record['qualify_frequency'] ?? 60),
                'send_rpid' => !empty($record['send_rpid']),
                'send_pai' => !empty($record['send_pai']),
                'trust_id_inbound' => !array_key_exists('trust_id_inbound', $record) || !empty($record['trust_id_inbound']),
                'auth_mode' => (string) ($record['auth_mode'] ?? 'outbound'),
                'registration' => (string) ($record['registration'] ?? 'send'),
                'match_hosts' => is_array($record['match_hosts'] ?? null) ? $record['match_hosts'] : [],
                'direction' => (string) ($record['direction'] ?? 'both'),
                'enabled' => !array_key_exists('enabled', $record) || !empty($record['enabled']),
                'notes' => $prefix !== '' ? 'Dial prefix ' . $prefix : '',
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->trunks->list() as $row) {
                if ((string) ($row['id'] ?? '') === $id) {
                    unset($row['secret']);

                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            unset($snapshot['id'], $snapshot['secret'], $snapshot['secret_enc']);
            $this->trunks->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->trunks->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
