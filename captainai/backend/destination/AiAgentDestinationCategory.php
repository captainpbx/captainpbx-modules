<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Destination;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** A switched-off agent still exists here: its calls go to its fallback. */
final class AiAgentDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
    ) {
    }

    public function type(): string
    {
        return 'ai_agent';
    }

    public function label(): string
    {
        return 'Voice agent';
    }

    public function order(): int
    {
        return 160;
    }

    public function requiresTarget(): bool
    {
        return true;
    }

    public function listTargets(TenantContext $context): array
    {
        if (!$this->modules->isEnabled('captainai')) {
            return [];
        }

        return array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'label' => (string) $r['name'], 'meta' => []], array_values($this->factory->tenant('captainai_agents', $context)->filter([], 'name')));
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        try {
            return $this->modules->isEnabled('captainai') && $this->row($context, $id) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug || !$this->exists($context, $id)) {
            throw new \RuntimeException('Voice agent no longer exists');
        }

        return ['Goto(' . EndpointName::aiAgent($slug, (string) $id) . ',s,1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $row = $this->row($context, $id);

        return $row !== null ? 'Voice agent: ' . $row['name'] : 'Missing voice agent';
    }

    /** @return array<string, mixed>|null */
    private function row(TenantContext $context, ?string $id): ?array
    {
        return $id === null || $id === '' ? null : $this->factory->tenant('captainai_agents', $context)->find($id);
    }
}
