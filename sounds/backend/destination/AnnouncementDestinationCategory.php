<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class AnnouncementDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'announcement';
    }

    public function label(): string
    {
        return 'Announcement';
    }

    public function order(): int
    {
        return 38;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('announcements', $context)->filter([['enabled', '=', 1]], 'name') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['name'],
                'meta' => [],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('announcements', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Announcement destination no longer exists');
        }
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::announcement($slug, $id) . ',s,1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('announcements', $context)->find($id) : null;

        return $row ? 'Announcement ' . (string) $row['name'] : 'Missing Announcement';
    }
}
