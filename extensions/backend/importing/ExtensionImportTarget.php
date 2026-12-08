<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Importing;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\Extensions\Service\ExtensionService;

final class ExtensionImportTarget implements ImportTarget
{
    public function __construct(
        private readonly ExtensionService $extensions,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly ApplyState $apply,
        private readonly ReservedDialNumbers $reserved,
    ) {
    }

    public function kind(): string
    {
        return 'extension';
    }

    public function dependsOn(): array
    {
        return ['team'];
    }

    public function naturalKey(array $record): string
    {
        return 'number:' . trim((string) ($record['number'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $number = preg_replace('/^number:/', '', $naturalKey) ?? '';
            if ($number === '') {
                return null;
            }
            foreach ($this->factory->tenant('extensions_extensions', $tenant)->where(['number' => $number]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        $number = trim((string) ($record['number'] ?? ''));
        if (preg_match('/^[0-9]{3,8}$/', $number) !== 1) {
            $suggest = $this->freeNumber($tenant, $number);
            $issues[] = new ImportIssue(
                ImportIssue::BLOCKER,
                'invalid_number',
                'number',
                [],
                ['number' => $suggest, 'renumber' => $suggest],
            );
        }
        $owner = $this->reserved->ownerOf($tenant, $number);
        if ($owner !== null) {
            $issues[] = new ImportIssue(
                ImportIssue::BLOCKER,
                'number_reserved',
                'number',
                ['owner' => $owner],
                ['renumber' => true],
            );
        }
        $existing = $this->findExisting($tenant, $this->naturalKey($record));
        if ($existing !== null) {
            $issues[] = new ImportIssue(
                ImportIssue::WARNING,
                'desk_exists',
                'number',
                [],
                ['renumber' => true, 'merge' => $existing->id],
            );
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            if (isset($record['team_ref'])) {
                $tid = $refs->get((string) $record['team_ref']);
                if ($tid !== null) {
                    $record['team_id'] = $tid;
                }
            }
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            $payload = $record;
            $payload['create_device'] = false;
            $payload['create_user'] = false;
            $payload['virtual'] = true;
            if ($existing === null) {
                $created = $this->extensions->create($payload, false);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            if ($mode === ImportMode::MergeEmpty) {
                foreach ($payload as $k => $v) {
                    $cur = $existing->values[$k] ?? null;
                    if ($cur !== null && $cur !== '' && $cur !== 0) {
                        unset($payload[$k]);
                    }
                }
                $payload['display_name'] = $payload['display_name'] ?? $existing->values['display_name'];
            }
            $this->extensions->update($existing->id, $payload, false);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('extensions_extensions', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $owned = [];
            foreach ([
                'display_name', 'email', 'outbound_cid', 'emergency_cid', 'language',
                'timezone', 'mobile', 'department', 'ring_timeout', 'call_waiting', 'dnd',
                'fwd_always', 'fwd_busy', 'fwd_noanswer', 'record_inbound', 'record_outbound',
                'call_group', 'pickup_group', 'account_code', 'fmfm_enabled', 'fmfm_strategy',
                'fmfm_list', 'team_id', 'notes',
            ] as $field) {
                if (array_key_exists($field, $snapshot)) {
                    $owned[$field] = $snapshot[$field];
                }
            }
            $this->extensions->update($id, $owned, false);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->extensions->delete($id, false);
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->apply->markPending();
    }

    private function freeNumber(TenantContext $tenant, string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            $digits = '100';
        }
        $try = $digits;
        if (strlen($try) < 3) {
            $try = $digits . str_repeat('0', 3 - strlen($digits));
        }
        if ($try === $digits && strlen($try) < 3) {
            $try = str_pad($try, 3, '0');
        }
        if ($try === $digits) {
            $try = $digits . '00';
        }
        if (strlen($try) > 8) {
            $try = substr($try, 0, 8);
        }
        if ($try === $digits) {
            $try = '1' . $digits;
        }
        for ($i = 0; $i < 400; $i++) {
            $n = (string) ((int) $try + $i);
            if (strlen($n) < 3) {
                $n = str_pad($n, 3, '0', STR_PAD_LEFT);
            }
            if (strlen($n) > 8) {
                break;
            }
            if ($n === $digits) {
                continue;
            }
            if ($this->reserved->ownerOf($tenant, $n) !== null) {
                continue;
            }
            if ($this->findExisting($tenant, 'number:' . $n) !== null) {
                continue;
            }

            return $n;
        }

        return '1000';
    }
}
