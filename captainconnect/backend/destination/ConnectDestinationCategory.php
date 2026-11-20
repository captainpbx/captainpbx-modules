<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Destination;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainConnect\Config\ConnectDialplan;

/** Base for the four Captain Connect destinations; one subclass per kind. */
abstract class ConnectDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
    ) {
    }

    abstract protected function kind(): string;

    public function type(): string
    {
        return 'connect_' . $this->kind();
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        if (!$this->on()) {
            return [];
        }
        $out = [];
        try {
            foreach ($this->factory->tenant('captainconnect_flows', $context)->filter([['kind', '=', $this->kind()], ['enabled', '=', 1]], 'name') as $r) {
                $out[] = ['id' => (string) $r['id'], 'label' => (string) $r['name'], 'meta' => []];
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        return $this->row($context, $id) !== null;
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        $row = $this->row($context, $id);
        $slug = $this->tenants->slug($context->tenantId());
        if ($row === null || !$slug) {
            throw new \RuntimeException('Captain Connect destination no longer exists');
        }

        return ['Goto(' . ConnectDialplan::context($slug, $this->kind(), (string) $row['id']) . ',s,1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $this->row($context, $id);

        return $row !== null ? $this->label() . ': ' . (string) $row['name'] : 'Missing ' . $this->label();
    }

    private function row(TenantContext $context, ?string $id): ?array
    {
        if ($id === null || $id === '' || !$this->on()) {
            return null;
        }
        try {
            $r = $this->factory->tenant('captainconnect_flows', $context)->find($id);
        } catch (\Throwable) {
            return null;
        }

        return $r !== null && (string) $r['kind'] === $this->kind() && (bool) $r['enabled'] ? $r : null;
    }

    private function on(): bool
    {
        try {
            return $this->modules->isEnabled('captainconnect');
        } catch (\Throwable) {
            return false;
        }
    }
}
