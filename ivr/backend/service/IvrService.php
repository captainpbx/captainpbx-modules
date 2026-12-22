<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStep;
use CaptainPbx\CaptainCore\Dialplan\CallStepDirectory;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Ivr\Config\StepRouting;

final class IvrService
{
    private const KINDS = ['play', 'announcement', 'moh', 'menu', 'destination', 'ai', 'agi', 'dialplan', 'hangup'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly DestinationRegistry $destinations,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly CallStepDirectory $steps,
    ) {
    }

    /** @return list<array{kind: string, id: string, name: string, results: list<string>, asks: bool}> scripts and dialplan this organization may use */
    public function steps(): array
    {
        $this->auth('ivr.read');

        return array_map(
            static fn (CallStep $s): array => ['kind' => $s->kind, 'id' => $s->id, 'name' => $s->name, 'results' => $s->results, 'asks' => $s->asks],
            $this->steps->available($this->current->requireTenant()),
        );
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('ivr.read');
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('ivr_flows', $ctx)->filter([], 'name');

        return array_map(fn (array $r): array => $this->publicFlow($r, $ctx, false), $rows);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('ivr.read');
        $ctx = $this->current->requireTenant();

        return $this->publicFlow($this->requireFlow($ctx, $id), $ctx, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('ivr.write');
        $ctx = $this->current->requireTenant();
        $template = (string) ($payload['template'] ?? 'classic_menu');
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $now = gmdate('Y-m-d H:i:s');
        $flowId = $this->factory->tenant('ivr_flows', $ctx)->insert([
            'name' => $name,
            'description' => trim((string) ($payload['description'] ?? '')),
            'enabled' => array_key_exists('enabled', $payload) ? (!empty($payload['enabled']) ? 1 : 0) : 1,
            'entry_node_id' => null,
            'record' => $this->recordValue($payload['record'] ?? 'inherit'),
            'goal_destinations_json' => json_encode([], JSON_THROW_ON_ERROR),
            'published_graph_json' => null,
            'published_at' => null,
            'draft_updated_at' => $now,
        ]);
        $entry = $this->seedTemplate($ctx, $flowId, $template);
        $this->factory->tenant('ivr_flows', $ctx)->update($flowId, [
            'entry_node_id' => $entry,
            'draft_updated_at' => $now,
        ]);
        $this->apply->markPending();

        return $this->publicFlow($this->requireFlow($ctx, $flowId), $ctx, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateMeta(string $id, array $payload): array
    {
        $this->auth('ivr.write');
        $ctx = $this->current->requireTenant();
        $row = $this->requireFlow($ctx, $id);
        $patch = [];
        if (array_key_exists('name', $payload)) {
            $name = trim((string) $payload['name']);
            if ($name === '') {
                throw new ValidationException(['name' => ['required']]);
            }
            $patch['name'] = $name;
        }
        if (array_key_exists('description', $payload)) {
            $patch['description'] = trim((string) $payload['description']);
        }
        if (array_key_exists('enabled', $payload)) {
            $patch['enabled'] = !empty($payload['enabled']) ? 1 : 0;
        }
        if (array_key_exists('record', $payload)) {
            $patch['record'] = $this->recordValue($payload['record']);
        }
        if (array_key_exists('goal_destinations', $payload) && is_array($payload['goal_destinations'])) {
            $patch['goal_destinations_json'] = json_encode($this->normalizeGoals($payload['goal_destinations'], $ctx), JSON_THROW_ON_ERROR);
        }
        if ($patch !== []) {
            $patch['draft_updated_at'] = gmdate('Y-m-d H:i:s');
            $this->factory->tenant('ivr_flows', $ctx)->update($id, $patch);
            $this->apply->markPending();
        }

        return $this->publicFlow($this->requireFlow($ctx, $id), $ctx, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function saveGraph(string $id, array $payload): array
    {
        $this->auth('ivr.write');
        $ctx = $this->current->requireTenant();
        $this->requireFlow($ctx, $id);
        $nodes = $payload['nodes'] ?? null;
        $edges = $payload['edges'] ?? null;
        $entry = isset($payload['entry_node_id']) ? trim((string) $payload['entry_node_id']) : null;
        if (!is_array($nodes) || !is_array($edges)) {
            throw new ValidationException(['graph' => ['nodes_and_edges_required']]);
        }
        $normalizedNodes = $this->normalizeNodes($nodes, $ctx);
        $nodeIds = array_column($normalizedNodes, 'id');
        if ($entry === null || $entry === '' || !in_array($entry, $nodeIds, true)) {
            throw new ValidationException(['entry_node_id' => ['must_reference_a_node']]);
        }
        $normalizedEdges = $this->normalizeEdges($edges, $nodeIds);

        $nodesRepo = $this->factory->tenant('ivr_nodes', $ctx);
        $edgesRepo = $this->factory->tenant('ivr_edges', $ctx);
        foreach ($nodesRepo->where(['flow_id' => $id]) as $old) {
            $nodesRepo->delete((string) $old['id']);
        }
        foreach ($edgesRepo->where(['flow_id' => $id]) as $old) {
            $edgesRepo->delete((string) $old['id']);
        }
        foreach ($normalizedNodes as $node) {
            $nodesRepo->insert([
                'id' => $node['id'],
                'flow_id' => $id,
                'kind' => $node['kind'],
                'label' => $node['label'],
                'config_json' => json_encode($node['config'], JSON_THROW_ON_ERROR),
                'canvas_x' => $node['canvas_x'],
                'canvas_y' => $node['canvas_y'],
            ]);
        }
        foreach ($normalizedEdges as $edge) {
            $edgesRepo->insert([
                'flow_id' => $id,
                'from_node_id' => $edge['from_node_id'],
                'to_node_id' => $edge['to_node_id'],
                'match_key' => $edge['match_key'],
            ]);
        }
        $this->factory->tenant('ivr_flows', $ctx)->update($id, [
            'entry_node_id' => $entry,
            'draft_updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->apply->markPending();

        return $this->publicFlow($this->requireFlow($ctx, $id), $ctx, true);
    }

    /** @return array<string, mixed> */
    public function publish(string $id): array
    {
        $this->auth('ivr.write');
        $ctx = $this->current->requireTenant();
        $flow = $this->requireFlow($ctx, $id);
        $graph = $this->draftGraph($ctx, $flow);
        $errors = $this->validateGraph($graph, $ctx);
        if ($errors !== []) {
            throw new ValidationException(['publish' => $errors]);
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->factory->tenant('ivr_flows', $ctx)->update($id, [
            'published_graph_json' => json_encode($graph, JSON_THROW_ON_ERROR),
            'published_at' => $now,
            'draft_updated_at' => $now,
        ]);
        $this->apply->markPending();

        return $this->publicFlow($this->requireFlow($ctx, $id), $ctx, true);
    }

    public function delete(string $id): void
    {
        $this->auth('ivr.write');
        $ctx = $this->current->requireTenant();
        $this->requireFlow($ctx, $id);
        $nodesRepo = $this->factory->tenant('ivr_nodes', $ctx);
        $edgesRepo = $this->factory->tenant('ivr_edges', $ctx);
        foreach ($nodesRepo->where(['flow_id' => $id]) as $old) {
            $nodesRepo->delete((string) $old['id']);
        }
        foreach ($edgesRepo->where(['flow_id' => $id]) as $old) {
            $edgesRepo->delete((string) $old['id']);
        }
        $this->factory->tenant('ivr_flows', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /**
     * @return list<array{tenant_slug: string, context: TenantContext, flows: list<array<string, mixed>>}>
     */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $flows = [];
            foreach ($this->factory->tenant('ivr_flows', $ctx)->filter([['enabled', '=', 1]], 'name') as $row) {
                if (empty($row['published_graph_json'])) {
                    continue;
                }
                $flows[] = $row;
            }
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'flows' => $flows,
            ];
        }

        return $out;
    }

    /** @return list<array{id: string, label: string, meta?: array<string, mixed>}> */
    public function listPublishedTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('ivr_flows', $context)->filter([['enabled', '=', 1]], 'name') as $row) {
            if (empty($row['published_graph_json'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['name'],
                'meta' => ['published_at' => $row['published_at'] ?? null],
            ];
        }

        return $out;
    }

    public function publishedExists(TenantContext $context, string $id): bool
    {
        $row = $this->factory->tenant('ivr_flows', $context)->find($id);
        return $row !== null && !empty($row['published_graph_json']) && !empty($row['enabled']);
    }

    public function publishedLabel(TenantContext $context, string $id): string
    {
        $row = $this->factory->tenant('ivr_flows', $context)->find($id);

        return $row ? 'IVR ' . (string) $row['name'] : 'Missing IVR';
    }

    /** @param array<string, mixed> $flow @return array<string, mixed> */
    private function publicFlow(array $flow, TenantContext $ctx, bool $withGraph): array
    {
        $id = (string) $flow['id'];
        $out = [
            'id' => $id,
            'name' => (string) $flow['name'],
            'description' => (string) ($flow['description'] ?? ''),
            'enabled' => (bool) $flow['enabled'],
            'entry_node_id' => $flow['entry_node_id'] ? (string) $flow['entry_node_id'] : null,
            'record' => (string) ($flow['record'] ?? 'inherit'),
            'goal_destinations' => $this->decodeJson($flow['goal_destinations_json'] ?? []),
            'published_at' => $flow['published_at'] ?? null,
            'draft_updated_at' => $flow['draft_updated_at'] ?? null,
            'has_published' => !empty($flow['published_graph_json']),
            'dirty' => $this->isDirty($flow),
        ];
        if ($withGraph) {
            $out['graph'] = $this->draftGraph($ctx, $flow);
        }

        return $out;
    }

    /** @param array<string, mixed> $flow */
    private function isDirty(array $flow): bool
    {
        if (empty($flow['published_graph_json'])) {
            return true;
        }
        $draft = (string) ($flow['draft_updated_at'] ?? '');
        $published = (string) ($flow['published_at'] ?? '');

        return $draft !== '' && $published !== '' && $draft > $published;
    }

    /**
     * @param array<string, mixed> $flow
     * @return array{entry_node_id: ?string, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function draftGraph(TenantContext $ctx, array $flow): array
    {
        $flowId = (string) $flow['id'];
        $nodes = [];
        foreach ($this->factory->tenant('ivr_nodes', $ctx)->where(['flow_id' => $flowId]) as $row) {
            $nodes[] = [
                'id' => (string) $row['id'],
                'kind' => (string) $row['kind'],
                'label' => (string) $row['label'],
                'config' => $this->decodeJson($row['config_json'] ?? []),
                'canvas_x' => (int) $row['canvas_x'],
                'canvas_y' => (int) $row['canvas_y'],
            ];
        }
        $edges = [];
        foreach ($this->factory->tenant('ivr_edges', $ctx)->where(['flow_id' => $flowId]) as $row) {
            $edges[] = [
                'id' => (string) $row['id'],
                'from_node_id' => (string) $row['from_node_id'],
                'to_node_id' => (string) $row['to_node_id'],
                'match_key' => (string) $row['match_key'],
            ];
        }

        return [
            'entry_node_id' => $flow['entry_node_id'] ? (string) $flow['entry_node_id'] : null,
            'nodes' => $nodes,
            'edges' => $edges,
        ];
    }

    /**
     * @param array{entry_node_id: ?string, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     * @return list<string>
     */
    private function validateGraph(array $graph, TenantContext $ctx): array
    {
        $errors = [];
        $steps = null;
        if ($graph['entry_node_id'] === null || $graph['entry_node_id'] === '') {
            $errors[] = 'missing_entry';
        }
        if ($graph['nodes'] === []) {
            $errors[] = 'empty_graph';
        }
        $ids = [];
        foreach ($graph['nodes'] as $node) {
            $ids[(string) $node['id']] = true;
            $kind = (string) $node['kind'];
            if ($kind === 'destination') {
                $cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
                $type = trim((string) ($cfg['destination_type'] ?? ''));
                $destId = trim((string) ($cfg['destination_id'] ?? '')) ?: null;
                $arg = trim((string) ($cfg['destination_arg'] ?? '')) ?: null;
                if ($type === '') {
                    $errors[] = 'destination_missing_type:' . $node['id'];
                    continue;
                }
                try {
                    $ref = new DestinationRef($type, $destId, $arg);
                } catch (\InvalidArgumentException) {
                    $errors[] = 'destination_invalid:' . $node['id'];
                    continue;
                }
                if (!$this->destinations->exists($ctx, $ref)) {
                    $errors[] = 'destination_unknown:' . $node['id'];
                }
            }
            if ($kind === 'ai') {
                $agent = trim((string) ($node['config']['destination_id'] ?? ''));
                if ($agent === '') {
                    $errors[] = 'ai_missing_agent:' . $node['id'];
                } elseif (!$this->destinations->exists($ctx, new DestinationRef('ai_agent', $agent))) {
                    $errors[] = 'ai_unknown_agent:' . $node['id'];
                }
                if ($this->elseLoops($graph, (string) $node['id'])) {
                    $errors[] = 'ai_else_loop:' . $node['id'];
                }
            }
            if (in_array($kind, CallStep::KINDS, true)) {
                $steps ??= array_map(static fn (CallStep $s): string => $s->kind . ':' . $s->id, $this->steps->available($ctx));
                $step = (string) ($node['config']['step_id'] ?? '');
                if ($step === '') {
                    $errors[] = 'step_missing:' . $node['id'];
                } elseif (!in_array($kind . ':' . $step, $steps, true)) {
                    $errors[] = 'step_unknown:' . $node['id'];
                }
                $else = array_filter($graph['edges'], static fn (array $e): bool => (string) $e['from_node_id'] === (string) $node['id'] && $e['match_key'] === 'else');
                if ($else === []) {
                    $errors[] = 'step_without_else:' . $node['id'];
                }
            }
            if ($kind === 'menu') {
                $hasDigit = false;
                $hasTimeout = false;
                $hasInvalid = false;
                foreach ($graph['edges'] as $edge) {
                    if ((string) $edge['from_node_id'] !== (string) $node['id']) {
                        continue;
                    }
                    $match = (string) $edge['match_key'];
                    if (preg_match('/^[0-9*#]$/', $match) === 1) {
                        $hasDigit = true;
                    }
                    if ($match === 'timeout') {
                        $hasTimeout = true;
                    }
                    if ($match === 'invalid') {
                        $hasInvalid = true;
                    }
                }
                if (!$hasDigit) {
                    $errors[] = 'menu_without_digits:' . $node['id'];
                }
                if (!$hasTimeout) {
                    $errors[] = 'menu_without_timeout:' . $node['id'];
                }
                if (!$hasInvalid) {
                    $errors[] = 'menu_without_invalid:' . $node['id'];
                }
            }
        }
        if ($graph['entry_node_id'] !== null && !isset($ids[$graph['entry_node_id']])) {
            $errors[] = 'entry_not_in_graph';
        }
        foreach ($graph['edges'] as $edge) {
            if (!isset($ids[(string) $edge['from_node_id']], $ids[(string) $edge['to_node_id']])) {
                $errors[] = 'edge_dangling';
            }
        }

        return $errors;
    }

    /**
     * True when Else comes back to the same AI step without the caller choosing anything.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph
     */
    private function elseLoops(array $graph, string $start): bool
    {
        $kinds = [];
        foreach ($graph['nodes'] as $n) {
            $kinds[(string) $n['id']] = (string) $n['kind'];
        }
        $seen = [];
        $at = $start;
        do {
            $seen[$at] = true;
            $port = match ($kinds[$at] ?? '') {
                'ai' => ['else'],
                'play', 'moh' => ['next', 'default'],
                default => [],
            };
            $next = null;
            foreach ($graph['edges'] as $e) {
                if ((string) $e['from_node_id'] === $at && in_array((string) $e['match_key'], $port, true)) {
                    $next = (string) $e['to_node_id'];
                    break;
                }
            }
            if ($next === $start) {
                return true;
            }
            $at = $next;
        } while ($at !== null && !isset($seen[$at]));

        return false;
    }

    /** @param list<mixed> $nodes @return list<array{id: string, kind: string, label: string, config: array<string, mixed>, canvas_x: int, canvas_y: int}> */
    private function normalizeNodes(array $nodes, TenantContext $ctx): array
    {
        $out = [];
        foreach ($nodes as $raw) {
            if (!is_array($raw)) {
                throw new ValidationException(['nodes' => ['invalid']]);
            }
            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '' || !Ulid::isValid($id)) {
                $id = Ulid::generate();
            }
            $kind = trim((string) ($raw['kind'] ?? ''));
            if (!in_array($kind, self::KINDS, true)) {
                throw new ValidationException(['nodes' => ['invalid_kind']]);
            }
            $config = is_array($raw['config'] ?? null) ? $raw['config'] : [];
            if ($kind === 'destination') {
                $type = trim((string) ($config['destination_type'] ?? ''));
                $destId = trim((string) ($config['destination_id'] ?? '')) ?: null;
                $arg = trim((string) ($config['destination_arg'] ?? '')) ?: null;
                if ($type !== '') {
                    try {
                        $ref = new DestinationRef($type, $destId, $arg);
                    } catch (\InvalidArgumentException) {
                        throw new ValidationException(['destination' => ['invalid']]);
                    }
                    // Allow saving incomplete draft destinations; publish validates exists().
                    unset($ref);
                }
                $config['return_to_ivr'] = !empty($config['return_to_ivr']);
                $moh = trim((string) ($config['moh_class_id'] ?? ''));
                $config['moh_class_id'] = $moh !== '' ? $moh : null;
            }
            if ($kind === 'ai') {
                $config = [
                    'destination_type' => 'ai_agent',
                    'destination_id' => trim((string) ($config['destination_id'] ?? '')) ?: null,
                    'destination_arg' => null,
                ];
            }
            if (in_array($kind, CallStep::KINDS, true)) {
                $prompt = trim((string) ($config['prompt_id'] ?? ''));
                $config = [
                    'step_id' => trim((string) ($config['step_id'] ?? '')) ?: null,
                    'rules' => array_slice(StepRouting::rules($config, []), 0, 40),
                    'dial_number' => !empty($config['dial_number']),
                    'prompt_id' => $prompt !== '' ? $prompt : null,
                ];
            }
            if ($kind === 'announcement') {
                $aid = trim((string) ($config['announcement_id'] ?? ''));
                $config['announcement_id'] = $aid !== '' ? $aid : null;
                $config['return_to_ivr'] = !empty($config['return_to_ivr']);
            }
            if ($kind === 'moh') {
                $moh = trim((string) ($config['moh_class_id'] ?? ''));
                $config['moh_class_id'] = $moh !== '' ? $moh : null;
            }
            if ($kind === 'menu') {
                $config['timeout_seconds'] = max(1, min(60, (int) ($config['timeout_seconds'] ?? 10)));
                $config['invalid_retries'] = max(0, min(9, (int) ($config['invalid_retries'] ?? 3)));
                $config['timeout_retries'] = max(0, min(9, (int) ($config['timeout_retries'] ?? 3)));
                $config['direct_dial'] = !empty($config['direct_dial']);
                $record = (string) ($config['record'] ?? 'inherit');
                $config['record'] = in_array($record, ['inherit', 'yes', 'no', 'ondemand'], true) ? $record : 'inherit';
                $config['cid_prefix'] = substr(trim((string) ($config['cid_prefix'] ?? '')), 0, 64);
                $config['alert_info'] = substr(trim((string) ($config['alert_info'] ?? '')), 0, 128);
                foreach (['prompt_id', 'timeout_prompt_id', 'invalid_prompt_id'] as $promptKey) {
                    $pid = trim((string) ($config[$promptKey] ?? ($promptKey === 'prompt_id' ? ($config['prompt'] ?? '') : '')));
                    $config[$promptKey] = $pid !== '' ? $pid : null;
                }
                unset($config['prompt']);
                $digits = [];
                if (isset($config['digits']) && is_array($config['digits'])) {
                    foreach ($config['digits'] as $digit) {
                        $d = trim((string) $digit);
                        if (preg_match('/^[0-9*#]$/', $d) === 1 && !in_array($d, $digits, true)) {
                            $digits[] = $d;
                        }
                    }
                }
                if ($digits !== []) {
                    $config['digits'] = $digits;
                }
            }
            if ($kind === 'play') {
                $pid = trim((string) ($config['prompt_id'] ?? ($config['prompt'] ?? '')));
                $config['prompt_id'] = $pid !== '' ? $pid : null;
                unset($config['prompt']);
            }
            $out[] = [
                'id' => $id,
                'kind' => $kind,
                'label' => trim((string) ($raw['label'] ?? $kind)) ?: $kind,
                'config' => $config,
                'canvas_x' => (int) ($raw['canvas_x'] ?? 0),
                'canvas_y' => (int) ($raw['canvas_y'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @param list<mixed> $edges
     * @param list<string> $nodeIds
     * @return list<array{from_node_id: string, to_node_id: string, match_key: string}>
     */
    private function normalizeEdges(array $edges, array $nodeIds): array
    {
        $set = array_fill_keys($nodeIds, true);
        $out = [];
        foreach ($edges as $raw) {
            if (!is_array($raw)) {
                throw new ValidationException(['edges' => ['invalid']]);
            }
            $from = trim((string) ($raw['from_node_id'] ?? ''));
            $to = trim((string) ($raw['to_node_id'] ?? ''));
            $match = trim((string) ($raw['match_key'] ?? 'next'));
            if (!isset($set[$from], $set[$to])) {
                throw new ValidationException(['edges' => ['unknown_node']]);
            }
            if ($match === '' || strlen($match) > 32 || !preg_match('/^[a-z0-9*#_:-]+$/i', $match)) {
                throw new ValidationException(['edges' => ['invalid_match']]);
            }
            $out[] = ['from_node_id' => $from, 'to_node_id' => $to, 'match_key' => $match];
        }

        return $out;
    }

    /** @param list<mixed> $goals @return list<array{type: string, id: ?string, arg: ?string}> */
    private function normalizeGoals(array $goals, TenantContext $ctx): array
    {
        $out = [];
        foreach ($goals as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $type = trim((string) ($raw['type'] ?? $raw['destination_type'] ?? ''));
            $id = trim((string) ($raw['id'] ?? $raw['destination_id'] ?? '')) ?: null;
            $arg = trim((string) ($raw['arg'] ?? $raw['destination_arg'] ?? '')) ?: null;
            if ($type === '') {
                continue;
            }
            try {
                $ref = new DestinationRef($type, $id, $arg);
            } catch (\InvalidArgumentException) {
                throw new ValidationException(['goal_destinations' => ['invalid']]);
            }
            if (!$this->destinations->exists($ctx, $ref)) {
                throw new ValidationException(['goal_destinations' => ['unknown']]);
            }
            $out[] = ['type' => $ref->type, 'id' => $ref->id, 'arg' => $ref->arg];
        }

        return $out;
    }

    private function seedTemplate(TenantContext $ctx, string $flowId, string $template): string
    {
        $playId = Ulid::generate();
        $menuId = Ulid::generate();
        $d1 = Ulid::generate();
        $d2 = Ulid::generate();
        $nodes = $this->factory->tenant('ivr_nodes', $ctx);
        $edges = $this->factory->tenant('ivr_edges', $ctx);
        if ($template === 'blank') {
            $nodes->insert([
                'id' => $playId, 'flow_id' => $flowId, 'kind' => 'play', 'label' => 'Start',
                'config_json' => json_encode(['prompt_id' => null], JSON_THROW_ON_ERROR), 'canvas_x' => 220, 'canvas_y' => 80,
            ]);

            return $playId;
        }
        if ($template === 'greeting_dest') {
            $nodes->insert([
                'id' => $playId, 'flow_id' => $flowId, 'kind' => 'play', 'label' => 'Greeting',
                'config_json' => json_encode(['prompt_id' => null], JSON_THROW_ON_ERROR), 'canvas_x' => 220, 'canvas_y' => 40,
            ]);
            $nodes->insert([
                'id' => $d1, 'flow_id' => $flowId, 'kind' => 'destination', 'label' => 'Send to…',
                'config_json' => json_encode(['destination_type' => 'hangup', 'destination_id' => null, 'destination_arg' => null], JSON_THROW_ON_ERROR),
                'canvas_x' => 220, 'canvas_y' => 220,
            ]);
            $edges->insert(['flow_id' => $flowId, 'from_node_id' => $playId, 'to_node_id' => $d1, 'match_key' => 'next']);

            return $playId;
        }
        // classic_menu - clear top→bottom path: Welcome → Menu → Press 1/2 + timeout/invalid
        $dTimeout = Ulid::generate();
        $dInvalid = Ulid::generate();
        $nodes->insert([
            'id' => $playId, 'flow_id' => $flowId, 'kind' => 'play', 'label' => 'Welcome',
            'config_json' => json_encode(['prompt_id' => null], JSON_THROW_ON_ERROR), 'canvas_x' => 420, 'canvas_y' => 40,
        ]);
        $nodes->insert([
            'id' => $menuId, 'flow_id' => $flowId, 'kind' => 'menu', 'label' => 'Main menu',
            'config_json' => json_encode([
                'prompt_id' => null,
                'timeout_prompt_id' => null,
                'invalid_prompt_id' => null,
                'timeout_seconds' => 10,
                'invalid_retries' => 3,
                'timeout_retries' => 3,
                'direct_dial' => false,
                'record' => 'inherit',
                'cid_prefix' => '',
                'alert_info' => '',
                'digits' => ['1', '2'],
            ], JSON_THROW_ON_ERROR),
            'canvas_x' => 380, 'canvas_y' => 200,
        ]);
        $hangupCfg = json_encode(['destination_type' => 'hangup', 'destination_id' => null, 'destination_arg' => null], JSON_THROW_ON_ERROR);
        $nodes->insert([
            'id' => $d1, 'flow_id' => $flowId, 'kind' => 'destination', 'label' => 'Press 1',
            'config_json' => $hangupCfg, 'canvas_x' => 40, 'canvas_y' => 420,
        ]);
        $nodes->insert([
            'id' => $d2, 'flow_id' => $flowId, 'kind' => 'destination', 'label' => 'Press 2',
            'config_json' => $hangupCfg, 'canvas_x' => 260, 'canvas_y' => 420,
        ]);
        $nodes->insert([
            'id' => $dTimeout, 'flow_id' => $flowId, 'kind' => 'destination', 'label' => 'On timeout',
            'config_json' => $hangupCfg, 'canvas_x' => 500, 'canvas_y' => 420,
        ]);
        $nodes->insert([
            'id' => $dInvalid, 'flow_id' => $flowId, 'kind' => 'destination', 'label' => 'On wrong key',
            'config_json' => $hangupCfg, 'canvas_x' => 720, 'canvas_y' => 420,
        ]);
        $edges->insert(['flow_id' => $flowId, 'from_node_id' => $playId, 'to_node_id' => $menuId, 'match_key' => 'next']);
        $edges->insert(['flow_id' => $flowId, 'from_node_id' => $menuId, 'to_node_id' => $d1, 'match_key' => '1']);
        $edges->insert(['flow_id' => $flowId, 'from_node_id' => $menuId, 'to_node_id' => $d2, 'match_key' => '2']);
        $edges->insert(['flow_id' => $flowId, 'from_node_id' => $menuId, 'to_node_id' => $dTimeout, 'match_key' => 'timeout']);
        $edges->insert(['flow_id' => $flowId, 'from_node_id' => $menuId, 'to_node_id' => $dInvalid, 'match_key' => 'invalid']);

        return $playId;
    }

    /** @return array<string, mixed> */
    private function requireFlow(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('ivr_flows', $ctx)->find($id) ?? throw new NotFoundException('IVR flow not found');
    }

    private function recordValue(mixed $value): string
    {
        $record = (string) $value;

        return in_array($record, ['inherit', 'yes', 'no', 'ondemand'], true) ? $record : 'inherit';
    }

    /** @return array<string, mixed>|list<mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
