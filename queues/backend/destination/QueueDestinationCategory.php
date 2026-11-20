<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class QueueDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'queue';
    }

    public function label(): string
    {
        return 'Queue';
    }

    public function order(): int
    {
        return 36;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('queues', $context)->filter([['enabled', '=', 1]], 'number') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['name'] . ' (' . (string) $row['number'] . ')',
                'meta' => ['number' => (string) $row['number']],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('queues', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Queue destination no longer exists');
        }
        $row = $this->factory->tenant('queues', $context)->find($id);
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || $row === null) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::queues($slug) . ',' . (string) $row['number'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        if ($id === null) {
            return 'Queue';
        }
        $row = $this->factory->tenant('queues', $context)->find($id);
        if ($row === null) {
            return 'Queue';
        }

        return (string) $row['name'] . ' (' . (string) $row['number'] . ')';
    }
}
