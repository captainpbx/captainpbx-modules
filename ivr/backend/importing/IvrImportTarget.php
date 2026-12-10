<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Importing\DeferredLink;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Ivr\Service\IvrService;

final class IvrImportTarget implements ImportTarget
{
    public function __construct(
        private readonly IvrService $ivr,
        private readonly DeferredLink $links,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
    ) {
    }

    public function kind(): string
    {
        return 'ivr';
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

        return $this->tenants->run($tenant, function () use ($tenant, $name, $naturalKey): ?ImportExisting {
            foreach ($this->factory->tenant('ivr_flows', $tenant)->all() as $row) {
                if ($name !== '' && strtolower((string) ($row['name'] ?? '')) === $name) {
                    return new ImportExisting((string) $row['id'], $row);
                }
                if ($naturalKey !== '' && (string) ($row['description'] ?? '') === $naturalKey) {
                    return new ImportExisting((string) $row['id'], $row);
                }
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        if (!empty($record['dest_blocked']) && empty($record['operator_destination'])) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true])];
        }
        $nodes = $record['nodes'] ?? [];
        if (is_array($nodes)) {
            foreach ($nodes as $node) {
                if (is_array($node) && !empty($node['config']['dest_blocked']) && empty($record['operator_destination'])) {
                    return [new ImportIssue(ImportIssue::BLOCKER, 'dest_unmapped', 'destination', [], ['picker' => true])];
                }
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
        if ($name === '') {
            return new ImportOutcome(ImportOutcome::SKIPPED, '');
        }
        $source = trim((string) ($record['source_id'] ?? ''));

        return $this->tenants->run($tenant, function () use ($tenant, $record, $name, $source, $mode, $refs): ImportOutcome {
            $existing = null;
            foreach ($this->factory->tenant('ivr_flows', $tenant)->all() as $row) {
                if (strtolower((string) ($row['name'] ?? '')) === strtolower($name) || ($source !== '' && (string) ($row['description'] ?? '') === $source)) {
                    $existing = (string) $row['id'];
                    break;
                }
            }
            if ($existing !== null && $mode === ImportMode::CreateOnly) {
                $this->remember($refs, $record, $existing);

                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing);
            }
            $id = $existing ?? (string) $this->ivr->create([
                'name' => $name,
                'description' => $source,
                'template' => 'blank',
                'enabled' => false,
            ])['id'];
            if ($existing !== null) {
                $this->ivr->updateMeta($id, ['name' => $name, 'description' => $source, 'enabled' => false]);
            }
            $graph = $this->graph($tenant, $record, $refs, false);
            $this->ivr->saveGraph($id, $graph);
            $this->ivr->publish($id);
            $this->ivr->updateMeta($id, ['enabled' => empty($record['dest_deferred']) && !isset($record['enabled']) ? true : !empty($record['enabled'])]);
            $this->remember($refs, $record, $id);

            return new ImportOutcome($existing === null ? ImportOutcome::CREATED : ImportOutcome::UPDATED, $id);
        });
    }

    public function linkDeferred(TenantContext $tenant, string $id, array $record, ImportRefs $refs): ?ImportIssue
    {
        if ($id === '') {
            return null;
        }
        $missing = false;
        $nodes = is_array($record['nodes'] ?? null) ? $record['nodes'] : [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $ref = trim((string) ($config['dest_ref'] ?? ''));
            if ($ref !== '' && $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref) === null && empty($record['operator_destination'])) {
                $missing = true;
            }
        }
        if ($missing) {
            return new ImportIssue(ImportIssue::BLOCKER, 'dest_unresolved', 'destination', [], ['picker' => true]);
        }
        $this->tenants->run($tenant, function () use ($tenant, $id, $record, $refs): void {
            $graph = $this->graph($tenant, $record, $refs, true);
            $this->ivr->saveGraph($id, $graph);
            $this->ivr->publish($id);
            $this->ivr->updateMeta($id, ['enabled' => true]);
        });

        return null;
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            $flow = $this->factory->tenant('ivr_flows', $tenant)->find($id);
            if ($flow === null) {
                return [];
            }

            return [
                'flow' => $this->plain($flow),
                'nodes' => array_map($this->plain(...), $this->factory->tenant('ivr_nodes', $tenant)->where(['flow_id' => $id])),
                'edges' => array_map($this->plain(...), $this->factory->tenant('ivr_edges', $tenant)->where(['flow_id' => $id])),
            ];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            $flow = is_array($snapshot['flow'] ?? null) ? $snapshot['flow'] : [];
            unset($flow['id'], $flow['tenant_id']);
            if ($flow !== []) {
                $this->factory->tenant('ivr_flows', $tenant)->update($id, $flow);
            }
            $nodes = $this->factory->tenant('ivr_nodes', $tenant);
            $edges = $this->factory->tenant('ivr_edges', $tenant);
            foreach ($nodes->where(['flow_id' => $id]) as $row) {
                $nodes->delete((string) $row['id']);
            }
            foreach ($edges->where(['flow_id' => $id]) as $row) {
                $edges->delete((string) $row['id']);
            }
            foreach ((array) ($snapshot['nodes'] ?? []) as $row) {
                if (is_array($row)) {
                    $nodes->insert($row);
                }
            }
            foreach ((array) ($snapshot['edges'] ?? []) as $row) {
                if (is_array($row)) {
                    $edges->insert($row);
                }
            }
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->ivr->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function plain(array $row): array
    {
        unset($row['created_at'], $row['updated_at'], $row['deleted_at']);

        return $row;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, entry_node_id: string}
     */
    private function graph(TenantContext $tenant, array $record, ImportRefs $refs, bool $link): array
    {
        $map = [];
        $nodes = [];
        foreach ((array) ($record['nodes'] ?? []) as $node) {
            if (!is_array($node)) {
                continue;
            }
            $local = (string) ($node['id'] ?? '');
            $id = Ulid::generate();
            $map[$local] = $id;
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            if (($node['kind'] ?? '') === 'play') {
                $pref = trim((string) ($config['prompt_ref'] ?? ''));
                $pid = $pref !== '' ? (string) ($refs->get($pref) ?? '') : '';
                $config = ['prompt_id' => $pid !== '' && $pid !== 'pending' ? $pid : null];
            }
            if (($node['kind'] ?? '') === 'destination') {
                $ref = trim((string) ($config['dest_ref'] ?? ''));
                $type = (string) ($config['destination_type'] ?? 'hangup');
                $destId = null;
                if (!empty($record['operator_destination'])) {
                    $type = (string) ($record['destination_type'] ?? 'hangup');
                    $destId = trim((string) ($record['destination_id'] ?? '')) ?: null;
                } elseif ($link && $ref !== '') {
                    $resolved = $this->links->resolve($tenant, $refs, $this->typeFor($ref), $ref, (string) ($config['destination_arg'] ?? ''));
                    if ($resolved !== null) {
                        $type = $resolved['type'];
                        $destId = $resolved['id'];
                    }
                } elseif ($ref !== '') {
                    $type = 'hangup';
                }
                $config = [
                    'destination_type' => $type !== '' ? $type : 'hangup',
                    'destination_id' => $destId,
                    'destination_arg' => null,
                    'return_to_ivr' => !empty($config['return_to_ivr']),
                ];
            }
            $nodes[] = [
                'id' => $id,
                'kind' => (string) ($node['kind'] ?? 'hangup'),
                'label' => (string) ($node['label'] ?? $node['kind'] ?? 'Step'),
                'config' => $config,
                'canvas_x' => (int) ($node['canvas_x'] ?? 0),
                'canvas_y' => (int) ($node['canvas_y'] ?? 0),
            ];
        }
        $edges = [];
        foreach ((array) ($record['edges'] ?? []) as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $from = $map[(string) ($edge['from'] ?? '')] ?? '';
            $to = $map[(string) ($edge['to'] ?? '')] ?? '';
            if ($from === '' || $to === '') {
                continue;
            }
            $edges[] = ['from_node_id' => $from, 'to_node_id' => $to, 'match_key' => (string) ($edge['match'] ?? 'next')];
        }
        $entry = $map[(string) ($record['entry'] ?? 'play')] ?? ($nodes[0]['id'] ?? '');

        return ['nodes' => $nodes, 'edges' => $edges, 'entry_node_id' => $entry];
    }

    /** @param array<string, mixed> $record */
    private function remember(ImportRefs $refs, array $record, string $id): void
    {
        $source = trim((string) ($record['source_id'] ?? ''));
        if ($source !== '') {
            $refs->put($source, $id);
        }
    }

    private function typeFor(string $ref): string
    {
        return match (true) {
            str_starts_with($ref, 'number:') => 'extension',
            str_starts_with($ref, 'ringgroup:') => 'ringgroup',
            str_starts_with($ref, 'queue:') => 'queue',
            str_starts_with($ref, 'conference:') => 'conference',
            str_starts_with($ref, 'page:') => 'page',
            str_starts_with($ref, 'announcement:') => 'announcement',
            str_starts_with($ref, 'profile:') => 'businesshours',
            str_starts_with($ref, 'parking:') => 'parking',
            str_starts_with($ref, 'ivr:') => 'ivr',
            default => 'hangup',
        };
    }
}
