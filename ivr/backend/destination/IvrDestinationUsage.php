<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Destination;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationUsage;
use CaptainPbx\CaptainCore\Dialplan\CallStep;

/** IVRs whose draft or published steps lead to a destination. */
final class IvrDestinationUsage implements DestinationUsage
{
    public function __construct(
        private readonly RecordsFactory $factory,
    ) {
    }

    public function usedBy(TenantContext $context, string $type, string $id): array
    {
        $uses = static function (mixed $config) use ($type, $id): bool {
            $c = is_string($config) ? json_decode($config, true) : $config;

            return is_array($c) && (in_array($type, CallStep::KINDS, true)
                ? ($c['step_id'] ?? '') === $id
                : ($c['destination_type'] ?? '') === $type && ($c['destination_id'] ?? '') === $id);
        };
        $drafts = [];
        foreach ($this->factory->tenant('ivr_nodes', $context)->filter([]) as $node) {
            if ($uses($node['config_json'] ?? null)) {
                $drafts[(string) $node['flow_id']] = true;
            }
        }
        $out = [];
        foreach ($this->factory->tenant('ivr_flows', $context)->filter([], 'name') as $flow) {
            $graph = $flow['published_graph_json'] ?? null;
            $graph = is_string($graph) ? json_decode($graph, true) : $graph;
            $live = array_filter(is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [], static fn (mixed $n): bool => is_array($n) && $uses($n['config'] ?? null));
            if (isset($drafts[(string) $flow['id']]) || $live !== []) {
                $out[] = 'IVR: ' . $flow['name'];
            }
        }

        return $out;
    }
}
