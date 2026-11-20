<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ExtensionDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string { return 'extension'; }
    public function label(): string { return 'Extensions'; }
    public function order(): int { return 10; }
    public function requiresTarget(): bool { return true; }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('extensions_extensions', $context)->filter([], 'number') as $row) {
            if (($row['status'] ?? 'active') !== 'active') {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['number'] . ' — ' . (string) $row['display_name'],
                'meta' => ['number' => (string) $row['number']],
            ];
        }
        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        return $id !== null && $this->factory->tenant('extensions_extensions', $context)->find($id) !== null;
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        $row = $id ? $this->factory->tenant('extensions_extensions', $context)->find($id) : null;
        if ($row === null) {
            throw new \RuntimeException('Extension destination no longer exists');
        }
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }
        return ['Goto(' . EndpointName::extensions($slug) . ',' . (string) $row['number'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('extensions_extensions', $context)->find($id) : null;
        return $row ? 'Ext ' . (string) $row['number'] . ' — ' . (string) $row['display_name'] : 'Missing extension';
    }
}
