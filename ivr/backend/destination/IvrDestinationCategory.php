<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class IvrDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string { return 'ivr'; }
    public function label(): string { return 'IVR'; }
    public function order(): int { return 40; }
    public function requiresTarget(): bool { return true; }

    public function listTargets(TenantContext $context): array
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

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('ivr_flows', $context)->find($id);

        return $row !== null && !empty($row['published_graph_json']) && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('IVR destination no longer exists or is unpublished');
        }
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::ivr($slug, $id) . ',s,1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('ivr_flows', $context)->find($id) : null;

        return $row ? 'IVR ' . (string) $row['name'] : 'Missing IVR';
    }
}
