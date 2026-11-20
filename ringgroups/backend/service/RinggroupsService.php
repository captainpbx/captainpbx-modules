<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Service;

use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class RinggroupsService
{
    /** @var list<string> */
    public const STRATEGIES = [
        'ringall',
        'hunt',
        'memoryhunt',
        'firstavailable',
        'firstnotonphone',
    ];

    /** @var list<string> */
    public const RECORDING_MODES = ['never', 'ondemand', 'always'];

    /** Map retired primary-check strategies onto their base strategy. */
    public static function normalizeStrategy(string $strategy): string
    {
        $strategy = strtolower(trim($strategy));
        if (str_ends_with($strategy, '-prim')) {
            $strategy = substr($strategy, 0, -5);
        }
        if (!in_array($strategy, self::STRATEGIES, true)) {
            return 'ringall';
        }

        return $strategy;
    }

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly DestinationRegistry $destinations,
        private readonly MohClassLookup $moh,
        private readonly PromptLookup $prompts,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly ?ReservedDialNumbers $reservedNumbers = null,
    ) {
    }

    /**
     * @return list<array{id: string, label: string, help: string}>
     */
    public static function strategyCatalog(): array
    {
        return [
            [
                'id' => 'ringall',
                'label' => 'Ring all',
                'help' => 'Rings every member at the same time until someone answers or ring time runs out. Choose this when anyone in the group can take the call and you want the fastest answer.',
            ],
            [
                'id' => 'hunt',
                'label' => 'Hunt',
                'help' => 'Rings members one at a time, from top to bottom of the member list. Each person rings for the full ring time before the next is tried. Choose this to prefer people higher on the list.',
            ],
            [
                'id' => 'memoryhunt',
                'label' => 'Memory hunt',
                'help' => 'Starts with the first member, then keeps them ringing while adding the next member each round (first, then first and second, then first, second and third). Choose this to keep earlier members involved as the group expands.',
            ],
            [
                'id' => 'firstavailable',
                'label' => 'First available',
                'help' => 'Rings only the first member who is not already on an active call. A phone that can take a waiting call still counts as available. Choose this to send the call to the first free person on the list.',
            ],
            [
                'id' => 'firstnotonphone',
                'label' => 'First not on phone',
                'help' => 'Rings only the first member whose phone is completely idle (not ringing and not in a call). Choose this when you do not want to interrupt someone who already has a call waiting or ringing.',
            ],
        ];
    }

    /**
     * @return list<array{id: string, label: string, help: string}>
     */
    public static function recordingCatalog(): array
    {
        return [
            [
                'id' => 'never',
                'label' => 'Never',
                'help' => 'This ring group does not start a recording. Someone can still start one later if their extension allows it. Choose this when the group should not record by default.',
            ],
            [
                'id' => 'ondemand',
                'label' => 'On demand',
                'help' => 'This ring group does not record automatically. Someone on the call can start recording with the recording feature code when policy allows. Choose this when recording should be optional.',
            ],
            [
                'id' => 'always',
                'label' => 'Always',
                'help' => 'Records the call as soon as it enters this ring group (both sides after answer). Choose this when every call to the group should be kept.',
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('ringgroups.read');

        return $this->listIn($this->current->requireTenant());
    }

    /** @return list<array{id: string, number: string, display_name: string}> */
    public function extensionOptions(): array
    {
        $this->auth('ringgroups.read');
        $tenantId = $this->current->requireTenant()->tenantId();
        $out = [];
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] !== $tenantId) {
                continue;
            }
            $out[] = [
                'id' => (string) $hint['id'],
                'number' => (string) $hint['number'],
                'display_name' => (string) $hint['display_name'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['number'], $b['number']));

        return $out;
    }

    /** @return list<array{id: string, name: string, asterisk_class: string}> */
    public function mohOptions(): array
    {
        $this->auth('ringgroups.read');

        return $this->moh->listClasses($this->current->requireTenant());
    }

    /** @return list<array{id: string, name: string, status: string}> */
    public function promptOptions(): array
    {
        $this->auth('ringgroups.read');

        return $this->prompts->listReady($this->current->requireTenant());
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('ringgroups.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('ringgroups.write');
        $ctx = $this->current->requireTenant();
        [$fields, $members] = $this->normalize($payload, [], $ctx);
        $id = $this->factory->tenant('ringgroups', $ctx)->insert($fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('ringgroups.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        [$fields, $members] = $this->normalize($payload, $old, $ctx);
        $this->factory->tenant('ringgroups', $ctx)->update($id, $fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('ringgroups.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        foreach ($this->factory->tenant('ringgroup_members', $ctx)->where(['ringgroup_id' => $id]) as $row) {
            $this->factory->tenant('ringgroup_members', $ctx)->delete((string) $row['id']);
        }
        $this->factory->tenant('ringgroups', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /**
     * @return list<array{
     *   tenant_slug: string,
     *   context: TenantContext,
     *   rows: list<array<string, mixed>>
     * }>
     */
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
            $this->factory->tenant('ringgroups', $ctx)->filter([], 'extension'),
        );
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('ringgroups', $ctx)->find($id)
            ?? throw new NotFoundException('Ring group not found');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function normalize(array $payload, array $old, TenantContext $ctx): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $extension = trim((string) ($payload['extension'] ?? $old['extension'] ?? ''));
        if ($name === '' || $extension === '') {
            throw new ValidationException(['ringgroup' => ['name_and_extension_required']]);
        }
        if (!preg_match('/^[0-9]{2,8}$/', $extension)) {
            throw new ValidationException(['extension' => ['digits_2_to_8']]);
        }
        $strategy = self::normalizeStrategy((string) ($payload['strategy'] ?? $old['strategy'] ?? 'ringall'));
        if (!in_array($strategy, self::STRATEGIES, true)) {
            throw new ValidationException(['strategy' => ['invalid']]);
        }
        $ringTime = (int) ($payload['ring_time'] ?? $old['ring_time'] ?? 20);
        $ringTime = max(5, min(300, $ringTime));
        $skipBusy = !empty($payload['skip_busy'] ?? $old['skip_busy'] ?? false) ? 1 : 0;
        $cid = trim((string) ($payload['cid_prefix'] ?? $old['cid_prefix'] ?? ''));
        $cid = $cid === '' ? null : mb_substr($cid, 0, 64);

        $recording = strtolower(trim((string) ($payload['recording'] ?? $old['recording'] ?? 'never')));
        if (!in_array($recording, self::RECORDING_MODES, true)) {
            throw new ValidationException(['recording' => ['invalid']]);
        }

        $mohId = $payload['moh_class_id'] ?? $old['moh_class_id'] ?? null;
        $mohId = is_string($mohId) && $mohId !== '' ? $mohId : null;
        if ($mohId !== null && $this->moh->asteriskClassName($ctx, $mohId) === null) {
            throw new ValidationException(['moh_class_id' => ['unknown']]);
        }

        $alert = trim((string) ($payload['alert_info'] ?? $old['alert_info'] ?? ''));
        $alert = $alert === '' ? null : mb_substr($alert, 0, 128);

        $announceId = $payload['announcement_prompt_id'] ?? $old['announcement_prompt_id'] ?? null;
        $announceId = is_string($announceId) && $announceId !== '' ? $announceId : null;
        if ($announceId !== null && !$this->prompts->exists($ctx, $announceId)) {
            throw new ValidationException(['announcement_prompt_id' => ['unknown']]);
        }

        $type = trim((string) ($payload['destination_type'] ?? $old['destination_type'] ?? 'hangup'));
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
        if ($ref->type === 'ringgroup' && $ref->id !== null && $ref->id === ($old['id'] ?? null)) {
            throw new ValidationException(['destination' => ['self_reference']]);
        }

        $this->assertExtensionAvailable($ctx, $extension, isset($old['id']) ? (string) $old['id'] : null);

        $memberIds = $payload['member_ids'] ?? $old['member_ids'] ?? [];
        if (!is_array($memberIds)) {
            throw new ValidationException(['member_ids' => ['invalid']]);
        }
        $members = [];
        foreach ($memberIds as $mid) {
            $id = trim((string) $mid);
            if ($id === '' || isset($members[$id])) {
                continue;
            }
            if ($this->extensions->findInCurrentTenant($id) === null && $this->findExtensionIn($ctx, $id) === null) {
                throw new ValidationException(['member_ids' => ['unknown_extension']]);
            }
            $members[$id] = $id;
        }
        $memberList = array_values($members);
        if ($memberList === []) {
            throw new ValidationException(['member_ids' => ['required']]);
        }

        return [
            [
                'name' => $name,
                'extension' => $extension,
                'strategy' => $strategy,
                'ring_time' => $ringTime,
                'skip_busy' => $skipBusy,
                'cid_prefix' => $cid,
                'recording' => $recording,
                'moh_class_id' => $mohId,
                'alert_info' => $alert,
                'announcement_prompt_id' => $announceId,
                'destination_type' => $ref->type,
                'destination_id' => $ref->id,
                'destination_arg' => $ref->arg,
                'enabled' => array_key_exists('enabled', $payload)
                    ? (!empty($payload['enabled']) ? 1 : 0)
                    : (!empty($old['enabled'] ?? true) ? 1 : 0),
            ],
            $memberList,
        ];
    }

    private function assertExtensionAvailable(TenantContext $ctx, string $extension, ?string $exceptGroupId): void
    {
        $this->reservedNumbers?->assertFree($ctx, $extension, 'extension');
        $tenantId = $ctx->tenantId();
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] === $tenantId && (string) $hint['number'] === $extension) {
                throw new ValidationException(['extension' => ['conflicts_with_extension']]);
            }
        }
        foreach ($this->factory->tenant('ringgroups', $ctx)->where(['extension' => $extension]) as $row) {
            if ($exceptGroupId !== null && (string) $row['id'] === $exceptGroupId) {
                continue;
            }
            throw new ValidationException(['extension' => ['unique']]);
        }
        try {
            foreach ($this->factory->tenant('page_groups', $ctx)->where(['extension' => $extension]) as $row) {
                throw new ValidationException(['extension' => ['conflicts_with_page']]);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
        }
        try {
            foreach ($this->factory->tenant('parking_lots', $ctx)->filter([]) as $row) {
                if ((string) $row['lot_extension'] === $extension) {
                    throw new ValidationException(['extension' => ['conflicts_with_parking']]);
                }
                $start = (int) $row['slot_start'];
                $count = (int) $row['slot_count'];
                $num = (int) $extension;
                if ($num >= $start && $num < $start + $count) {
                    throw new ValidationException(['extension' => ['conflicts_with_parking']]);
                }
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
        }
    }

    /** @return array{id: string, number: string, display_name: string}|null */
    private function findExtensionIn(TenantContext $ctx, string $extensionId): ?array
    {
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === $extensionId && (string) $hint['tenant_id'] === $ctx->tenantId()) {
                return [
                    'id' => (string) $hint['id'],
                    'number' => (string) $hint['number'],
                    'display_name' => (string) $hint['display_name'],
                ];
            }
        }

        return null;
    }

    /** @param list<string> $memberIds */
    private function replaceMembers(TenantContext $ctx, string $groupId, array $memberIds): void
    {
        foreach ($this->factory->tenant('ringgroup_members', $ctx)->where(['ringgroup_id' => $groupId]) as $row) {
            $this->factory->tenant('ringgroup_members', $ctx)->delete((string) $row['id']);
        }
        $sort = 0;
        foreach ($memberIds as $extensionId) {
            $this->factory->tenant('ringgroup_members', $ctx)->insert([
                'ringgroup_id' => $groupId,
                'extension_id' => $extensionId,
                'sort' => $sort++,
            ]);
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['strategy'] = self::normalizeStrategy((string) ($row['strategy'] ?? 'ringall'));
        $row['skip_busy'] = !empty($row['skip_busy']);
        $row['enabled'] = !empty($row['enabled']);
        $row['ring_time'] = (int) ($row['ring_time'] ?? 20);
        $row['recording'] = (string) ($row['recording'] ?? 'never');
        $row['moh_class_id'] = isset($row['moh_class_id']) && is_string($row['moh_class_id']) && $row['moh_class_id'] !== ''
            ? $row['moh_class_id']
            : null;
        $row['alert_info'] = isset($row['alert_info']) && is_string($row['alert_info']) && $row['alert_info'] !== ''
            ? $row['alert_info']
            : null;
        $row['announcement_prompt_id'] = isset($row['announcement_prompt_id']) && is_string($row['announcement_prompt_id']) && $row['announcement_prompt_id'] !== ''
            ? $row['announcement_prompt_id']
            : null;
        $members = [];
        $memberIds = [];
        foreach ($this->factory->tenant('ringgroup_members', $ctx)->filter(
            [['ringgroup_id', '=', (string) $row['id']]],
            'sort',
            'ASC',
        ) as $m) {
            $ext = $this->findExtensionIn($ctx, (string) $m['extension_id']);
            $memberIds[] = (string) $m['extension_id'];
            $members[] = [
                'extension_id' => (string) $m['extension_id'],
                'number' => $ext['number'] ?? '',
                'display_name' => $ext['display_name'] ?? '',
                'sort' => (int) ($m['sort'] ?? 0),
            ];
        }
        $row['members'] = $members;
        $row['member_ids'] = $memberIds;
        $ref = new DestinationRef(
            (string) ($row['destination_type'] ?? 'hangup'),
            isset($row['destination_id']) && is_string($row['destination_id']) ? $row['destination_id'] : null,
            isset($row['destination_arg']) && is_string($row['destination_arg']) ? $row['destination_arg'] : null,
        );
        $row['destination_label'] = $this->destinations->labelFor($ctx, $ref);

        return $row;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
