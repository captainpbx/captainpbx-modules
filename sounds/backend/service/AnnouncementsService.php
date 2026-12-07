<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class AnnouncementsService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly DestinationRegistry $destinations,
        private readonly PromptLookup $prompts,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('sounds.read');
        return $this->listIn($this->current->requireTenant());
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalize($payload, []);
        $id = $this->factory->tenant('announcements', $ctx)->insert($fields);
        $this->apply->markPending();
        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        $fields = $this->normalize($payload, $old);
        $this->factory->tenant('announcements', $ctx)->update($id, $fields);
        $this->apply->markPending();
        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->factory->tenant('announcements', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /** @return list<array{tenant_slug: string, context: TenantContext, rows: list<array<string, mixed>>}> */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'rows' => $this->listIn($ctx),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        return array_map(
            fn (array $r): array => $this->hydrate($r, $ctx),
            $this->factory->tenant('announcements', $ctx)->filter([], 'name'),
        );
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('announcements', $ctx)->find($id)
            ?? throw new NotFoundException('Announcement not found');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function normalize(array $payload, array $old): array
    {
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $promptId = trim((string) ($payload['prompt_id'] ?? $old['prompt_id'] ?? ''));
        if ($name === '' || $promptId === '') {
            throw new ValidationException(['announcement' => ['name_and_prompt_required']]);
        }
        if (!$this->prompts->exists($ctx, $promptId)) {
            throw new ValidationException(['prompt_id' => ['That message is missing or not ready']]);
        }
        $type = trim((string) ($payload['destination_type'] ?? $old['destination_type'] ?? ''));
        $destId = $payload['destination_id'] ?? $old['destination_id'] ?? null;
        $arg = $payload['destination_arg'] ?? $old['destination_arg'] ?? null;
        if ($type === '') {
            throw new ValidationException(['destination' => ['required']]);
        }
        $ref = new DestinationRef(
            $type,
            is_string($destId) && $destId !== '' ? $destId : null,
            is_string($arg) && $arg !== '' ? $arg : null,
        );
        if (!$this->destinations->exists($ctx, $ref)) {
            throw new ValidationException(['destination' => ['unknown_or_cross_tenant']]);
        }
        if ($ref->type === 'announcement' && $ref->id !== null && $ref->id === ($old['id'] ?? null)) {
            throw new ValidationException(['destination' => ['self_reference']]);
        }

        return [
            'name' => $name,
            'prompt_id' => $promptId,
            'destination_type' => $ref->type,
            'destination_id' => $ref->id,
            'destination_arg' => $ref->arg,
            'allow_skip' => !empty($payload['allow_skip'] ?? $old['allow_skip'] ?? false) ? 1 : 0,
            'return_to_ivr' => !empty($payload['return_to_ivr'] ?? $old['return_to_ivr'] ?? false) ? 1 : 0,
            'no_answer' => !empty($payload['no_answer'] ?? $old['no_answer'] ?? false) ? 1 : 0,
            'enabled' => array_key_exists('enabled', $payload)
                ? (!empty($payload['enabled']) ? 1 : 0)
                : (!empty($old['enabled'] ?? true) ? 1 : 0),
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        foreach (['allow_skip', 'return_to_ivr', 'no_answer', 'enabled'] as $b) {
            $row[$b] = !empty($row[$b]);
        }
        $ref = new DestinationRef(
            (string) $row['destination_type'],
            $row['destination_id'] ? (string) $row['destination_id'] : null,
            $row['destination_arg'] ? (string) $row['destination_arg'] : null,
        );
        $row['destination_label'] = $this->destinations->exists($ctx, $ref)
            ? $this->destinations->labelFor($ctx, $ref)
            : 'Missing destination';
        $ready = $this->prompts->listReady($ctx);
        $promptName = null;
        foreach ($ready as $p) {
            if ($p['id'] === (string) $row['prompt_id']) {
                $promptName = $p['name'];
                break;
            }
        }
        $row['prompt_name'] = $promptName ?? 'Missing prompt';

        return $row;
    }

    private function auth(string $permission): void
    {
        $identity = $this->session->requireIdentity();
        $alts = match ($permission) {
            'sounds.read' => ['sounds.read', 'prompts.read', 'announcements.read'],
            'sounds.write', 'sounds.admin' => ['sounds.write', 'sounds.admin', 'prompts.write', 'prompts.admin', 'announcements.write'],
            default => [$permission],
        };
        foreach ($alts as $alt) {
            if ($this->authorizer->can($identity, $alt)) {
                return;
            }
        }
        $this->authorizer->authorize($identity, $permission);
    }
}
