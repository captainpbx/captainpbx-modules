<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\CallingPolicy\Service\CallingPolicyService;

final class CallingPolicyImportTarget implements ImportTarget
{
    public function __construct(
        private readonly CallingPolicyService $policies,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'calling_policy';
    }

    public function dependsOn(): array
    {
        return ['outbound_route', 'businesshours_profile'];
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
            foreach ($this->policies->list() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (!empty($record['hours_only'])) {
            return [];
        }
        $pins = $this->pins($record['pin'] ?? null);
        if ($pins === []) {
            return [new ImportIssue(ImportIssue::WARNING, 'pin_invalid', 'pin')];
        }
        $routeRef = trim((string) ($record['route_ref'] ?? ''));
        if ($routeRef !== '') {
            $id = $refs->get($routeRef);
            if ($id === null || $id === '') {
                return [new ImportIssue(ImportIssue::WARNING, 'no_trunk', 'route_ref')];
            }
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        if ($mode === ImportMode::Skip) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $name = trim((string) ($record['name'] ?? ''));
        if (!empty($record['hours_only'])) {
            return $this->hoursPolicy($tenant, $record, $mode, $refs, $name);
        }
        $pins = $this->pins($record['pin'] ?? null);
        if ($name === '' || $pins === []) {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $routeIds = [];
        $routeRef = trim((string) ($record['route_ref'] ?? ''));
        if ($routeRef !== '') {
            $routeId = $refs->get($routeRef) ?? '';
            if ($routeId === '' || $routeId === 'pending') {
                return new ImportOutcome(ImportOutcome::SKIPPED, '');
            }
            $routeIds[] = $routeId;
        }

        return $this->tenants->run($tenant, function () use ($name, $pins, $routeIds, $mode): ImportOutcome {
            foreach ($this->policies->list() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $list = $this->policies->createPinList([
                'name' => $name,
                'pins' => $pins,
            ]);
            $scope = $routeIds === [] ? 'all_non_emergency' : 'listed_routes';
            $created = $this->policies->create([
                'name' => $name,
                'kind' => 'outside',
                'enabled' => true,
                'outbound_mode' => $routeIds === [] ? 'all' : 'selected',
                'outbound_route_ids' => $routeIds,
                'pin_scope' => $scope,
                'pin_list_id' => (string) ($list['id'] ?? ''),
                'pin_route_ids' => $routeIds,
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $row = $this->factory->tenant('calling_policies', $tenant)->find($id);

            return $row ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $fields = [];
            foreach (['name', 'enabled', 'pin_scope', 'pin_list_id'] as $key) {
                if (array_key_exists($key, $snapshot)) {
                    $fields[$key] = $snapshot[$key];
                }
            }
            if ($fields !== []) {
                $this->factory->tenant('calling_policies', $tenant)->update($id, $fields);
            }
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('calling_policies', $tenant)->find($id);
            if ($row === null) {
                return;
            }
            $pinList = (string) ($row['pin_list_id'] ?? '');
            $this->policies->delete($id);
            if ($pinList !== '') {
                $this->policies->deletePinList($pinList);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    private function hoursPolicy(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs, string $name): ImportOutcome
    {
        if ($name === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $profile = trim((string) ($record['profile_ref'] ?? ''));
        $profileId = $profile !== '' ? (string) ($refs->get($profile) ?? '') : '';
        $route = trim((string) ($record['route_ref'] ?? ''));
        $routeId = $route !== '' ? (string) ($refs->get($route) ?? '') : '';
        if ($profileId === '' || $profileId === 'pending' || $routeId === '' || $routeId === 'pending') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }

        return $this->tenants->run($tenant, function () use ($name, $profileId, $routeId, $mode): ImportOutcome {
            foreach ($this->policies->list() as $row) {
                if ((string) ($row['name'] ?? '') === $name) {
                    return new ImportOutcome(
                        $mode === ImportMode::CreateOnly ? ImportOutcome::UNCHANGED : ImportOutcome::UPDATED,
                        (string) $row['id'],
                    );
                }
            }
            $created = $this->policies->create([
                'name' => $name,
                'kind' => 'outside',
                'enabled' => true,
                'outbound_mode' => 'selected',
                'outbound_route_ids' => [$routeId],
                'pin_scope' => 'none',
                'business_hours_profile_id' => $profileId,
            ]);

            return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
        });
    }

    /** @return list<string> */
    private function pins(mixed $value): array
    {
        $parts = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($parts as $part) {
            $pin = trim((string) $part);
            if (preg_match('/^[0-9]{3,12}$/', $pin) === 1) {
                $out[] = $pin;
            }
        }

        return $out;
    }
}
