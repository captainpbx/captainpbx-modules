<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ConferenceDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'conference';
    }

    public function label(): string
    {
        return 'Conference';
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
        foreach ($this->factory->tenant('conference_rooms', $context)->filter([['enabled', '=', 1]], 'number') as $row) {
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
        $row = $this->factory->tenant('conference_rooms', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Conference destination no longer exists');
        }
        $row = $this->factory->tenant('conference_rooms', $context)->find($id);
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || $row === null) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::conferences($slug) . ',' . (string) $row['number'] . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('conference_rooms', $context)->find($id) : null;

        return $row
            ? 'Conference ' . (string) $row['name'] . ' (' . (string) $row['number'] . ')'
            : 'Missing conference';
    }
}
