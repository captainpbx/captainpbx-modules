<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ConferenceDirectoryDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'conference_directory';
    }

    public function label(): string
    {
        return 'Conference directory';
    }

    public function order(): int
    {
        return 39;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('conference_directories', $context)->filter([['enabled', '=', 1]], 'number') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => (string) $row['name'] . ' (' . (string) $row['number'] . ')',
                'meta' => ['extension' => (string) $row['number']],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('conference_directories', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Conference directory destination no longer exists');
        }
        $row = $this->factory->tenant('conference_directories', $context)->find($id);
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || $row === null) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::conferences($slug) . ',' . (string) $row['number'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('conference_directories', $context)->find($id) : null;

        return $row
            ? 'Conference directory ' . (string) $row['name'] . ' (' . (string) $row['number'] . ')'
            : 'Missing conference directory';
    }
}
