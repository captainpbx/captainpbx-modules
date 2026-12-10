<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Importing;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\FeatureCodes\Service\FeatureCodesService;

final class FeatureCodeImportTarget implements ImportTarget
{
    public function __construct(
        private readonly FeatureCodesService $codes,
        private readonly ReservedDialNumbers $reserved,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'feature_code';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function naturalKey(array $record): string
    {
        $source = trim((string) ($record['source_id'] ?? ''));

        return $source !== '' ? $source : 'feature:' . trim((string) ($record['feature_id'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        $id = str_starts_with($naturalKey, 'feature:') ? substr($naturalKey, 8) : $naturalKey;

        return $this->tenants->run($tenant, function () use ($id): ?ImportExisting {
            foreach ($this->codes->list() as $row) {
                if ((string) ($row['id'] ?? '') !== $id) {
                    continue;
                }
                if (!empty($row['pattern_overridden']) || !empty($row['enabled_overridden'])) {
                    return new ImportExisting($id, $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $pattern = trim((string) ($record['pattern'] ?? ''));
        $digits = ltrim($pattern, '*#');
        if ($digits !== '' && preg_match('/^[0-9]{2,8}$/', $digits) === 1) {
            $owner = $this->reserved->ownerOf($tenant, $digits);
            if ($owner !== null) {
                return [new ImportIssue(ImportIssue::BLOCKER, 'feature_conflict', 'pattern', ['number' => $digits, 'owner' => $owner], ['picker' => true])];
            }
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $featureId = trim((string) ($record['feature_id'] ?? ''));
        if ($featureId === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($record, $featureId): ImportOutcome {
            $before = null;
            foreach ($this->codes->list() as $row) {
                if ((string) ($row['id'] ?? '') === $featureId) {
                    $before = $row;
                    break;
                }
            }
            if ($before === null) {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $existed = !empty($before['pattern_overridden']) || !empty($before['enabled_overridden']);
            $this->codes->update($featureId, [
                'pattern' => (string) ($record['pattern'] ?? $before['pattern']),
                'enabled' => array_key_exists('enabled', $record) ? !empty($record['enabled']) : (bool) $before['enabled'],
            ]);

            return new ImportOutcome($existed ? ImportOutcome::UPDATED : ImportOutcome::CREATED, $featureId);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($id): array {
            foreach ($this->codes->list() as $row) {
                if ((string) ($row['id'] ?? '') === $id) {
                    return $row;
                }
            }

            return [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            if ($snapshot === []) {
                $this->codes->reset($id);

                return;
            }
            $this->codes->update($id, [
                'pattern' => (string) ($snapshot['pattern'] ?? ''),
                'enabled' => !empty($snapshot['enabled']),
            ]);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->codes->reset($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }
}
