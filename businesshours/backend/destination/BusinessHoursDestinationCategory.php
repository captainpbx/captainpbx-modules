<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class BusinessHoursDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string
    {
        return 'businesshours';
    }

    public function label(): string
    {
        return 'Business Hours';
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
        foreach ($this->factory->tenant('businesshours_profiles', $context)->filter([['enabled', '=', 1]], 'name') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => trim((string) ($row['code'] ?? '')) !== ''
                    ? (string) $row['name'] . ' (*28' . trim((string) $row['code']) . ')'
                    : (string) $row['name'],
                'meta' => ['override' => $row['override'] ?? 'auto'],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        if ($id === null) {
            return false;
        }
        $row = $this->factory->tenant('businesshours_profiles', $context)->find($id);

        return $row !== null && !empty($row['enabled']);
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        if ($id === null || !$this->exists($context, $id, $arg)) {
            throw new \RuntimeException('Business Hours destination no longer exists');
        }
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug) {
            throw new \RuntimeException('Destination tenant no longer exists');
        }

        return ['Goto(' . EndpointName::businessHours($slug, $id) . ',s,1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $id ? $this->factory->tenant('businesshours_profiles', $context)->find($id) : null;

        return $row ? 'Business Hours ' . (string) $row['name'] . $this->codeSuffix($row) : 'Missing Business Hours';
    }

    /** @param array<string, mixed> $row */
    private function codeSuffix(array $row): string
    {
        $code = trim((string) ($row['code'] ?? ''));

        return $code !== '' ? ' (*28' . $code . ')' : '';
    }
}
