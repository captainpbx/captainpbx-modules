<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class PageDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'page';
    }

    public function label(): string
    {
        return 'Page group';
    }

    public function order(): int
    {
        return 42;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('page_groups', $context)->filter([['enabled', '=', 1]], 'extension') as $row) {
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
        $row = $this->factory->tenant('page_groups', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Page group destination no longer exists');
        }
        $row = $this->factory->tenant('page_groups', $context)->find($id);
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || $row === null) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::page($slug) . ',' . (string) $row['extension'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('page_groups', $context)->find($id) : null;

        return $row
            ? 'Page group ' . (string) $row['name'] . ' (' . (string) $row['extension'] . ')'
            : 'Missing page group';
    }
}
