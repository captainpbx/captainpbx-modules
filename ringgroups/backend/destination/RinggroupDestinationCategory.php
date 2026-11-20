<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class RinggroupDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'ringgroup';
    }

    public function label(): string
    {
        return 'Ring group';
    }

    public function order(): int
    {
        return 35;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('ringgroups', $context)->filter([['enabled', '=', 1]], 'extension') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['name'] . ' (' . (string) $row['extension'] . ')',
                'meta' => ['extension' => (string) $row['extension']],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('ringgroups', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Ring group destination no longer exists');
        }
        $row = $this->factory->tenant('ringgroups', $context)->find($id);
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || $row === null) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::ringgroups($slug) . ',' . (string) $row['extension'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('ringgroups', $context)->find($id) : null;

        return $row
            ? 'Ring group ' . (string) $row['name'] . ' (' . (string) $row['extension'] . ')'
            : 'Missing ring group';
    }
}
