<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Service;

use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class PagingService
{
    private const BUSY_MODES = ['skip', 'force'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly ?ReservedDialNumbers $reservedNumbers = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('paging.read');

        return $this->listIn($this->current->requireTenant());
    }

    /** @return list<array{id: string, number: string, display_name: string}> */
    public function extensionOptions(): array
    {
        $this->auth('paging.read');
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

    /**
     * @return list<array{id: string, label: string, help: string}>
     */
    public static function busyCatalog(): array
    {
        return [
            [
                'id' => 'skip',
                'label' => 'Skip busy',
                'help' => 'Do not page members who are already on a call. Idle members still hear the page. Use this for everyday announce so you do not barge a live conversation.',
            ],
            [
                'id' => 'force',
                'label' => 'Force',
                'help' => 'Page every member, even if they are on a call. The phone must support auto-answer barge. Use this for emergency or must-hear pages.',
            ],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function alertCatalog(): array
    {
        return [
            [
                'id' => 'info=alert-autoanswer',
                'label' => 'Standard auto-answer',
                'help' => 'Sends Alert-Info <http://127.0.0.1>;info=alert-autoanswer first. Most SIP phones and paging speakers look for this. Every page also sends Call-Info answer-after=0, Answer-Mode Auto, and the other tokens below.',
            ],
            [
                'id' => 'Ring Answer',
                'label' => 'Ring Answer',
                'help' => 'Sends a bare Alert-Info token Ring Answer first (not wrapped in a URI). Some desk phones only auto-answer when they see this exact token first.',
            ],
            [
                'id' => 'Intercom',
                'label' => 'Intercom',
                'help' => 'Sends a bare Alert-Info token Intercom first. Some desk phones use this token for hands-free page.',
            ],
            [
                'id' => 'ring-answer',
                'label' => 'ring-answer',
                'help' => 'Sends a bare Alert-Info token ring-answer first (lowercase, hyphen). Some Asterisk-branded desk phones look for this spelling.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('paging.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('paging.write');
        $ctx = $this->current->requireTenant();
        [$fields, $members] = $this->normalize($payload, [], $ctx);
        $id = $this->factory->tenant('page_groups', $ctx)->insert($fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('paging.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        [$fields, $members] = $this->normalize($payload, $old, $ctx);
        $this->factory->tenant('page_groups', $ctx)->update($id, $fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('paging.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        foreach ($this->factory->tenant('page_group_members', $ctx)->where(['page_group_id' => $id]) as $row) {
            $this->factory->tenant('page_group_members', $ctx)->delete((string) $row['id']);
        }
        $this->factory->tenant('page_groups', $ctx)->delete($id);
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
            $this->factory->tenant('page_groups', $ctx)->filter([], 'extension'),
        );
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('page_groups', $ctx)->find($id)
            ?? throw new NotFoundException('Page group not found');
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
            throw new ValidationException(['page' => ['name_and_extension_required']]);
        }
        if (!preg_match('/^[0-9]{2,8}$/', $extension)) {
            throw new ValidationException(['extension' => ['digits_2_to_8']]);
        }
        $busy = strtolower(trim((string) ($payload['busy_mode'] ?? $old['busy_mode'] ?? 'skip')));
        if (!in_array($busy, self::BUSY_MODES, true)) {
            throw new ValidationException(['busy_mode' => ['invalid']]);
        }
        $alert = trim((string) ($payload['alert_info'] ?? $old['alert_info'] ?? 'info=alert-autoanswer'));
        $alert = preg_replace('/[^\w.=+\- ]/', '', $alert) ?? '';
        $alert = trim($alert);
        if ($alert === '' || str_contains(strtolower($alert), 'answer-after')) {
            $alert = 'info=alert-autoanswer';
        }
        $alert = mb_substr($alert, 0, 128);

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
            if ($this->findExtensionIn($ctx, $id) === null) {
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
                'duplex' => array_key_exists('duplex', $payload)
                    ? (!empty($payload['duplex']) ? 1 : 0)
                    : (!empty($old['duplex'] ?? false) ? 1 : 0),
                'busy_mode' => $busy,
                'alert_info' => $alert,
                'allow_transfer_in' => array_key_exists('allow_transfer_in', $payload)
                    ? (!empty($payload['allow_transfer_in']) ? 1 : 0)
                    : (!empty($old['allow_transfer_in'] ?? false) ? 1 : 0),
                'page_mode' => 'live',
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
        foreach ($this->factory->tenant('page_groups', $ctx)->where(['extension' => $extension]) as $row) {
            if ($exceptGroupId !== null && (string) $row['id'] === $exceptGroupId) {
                continue;
            }
            throw new ValidationException(['extension' => ['unique']]);
        }
        try {
            foreach ($this->factory->tenant('ringgroups', $ctx)->where(['extension' => $extension]) as $row) {
                throw new ValidationException(['extension' => ['conflicts_with_ringgroup']]);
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
        foreach ($this->factory->tenant('page_group_members', $ctx)->where(['page_group_id' => $groupId]) as $row) {
            $this->factory->tenant('page_group_members', $ctx)->delete((string) $row['id']);
        }
        $sort = 0;
        foreach ($memberIds as $extensionId) {
            $this->factory->tenant('page_group_members', $ctx)->insert([
                'page_group_id' => $groupId,
                'extension_id' => $extensionId,
                'sort' => $sort++,
            ]);
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['duplex'] = !empty($row['duplex']);
        $row['allow_transfer_in'] = !empty($row['allow_transfer_in']);
        $row['enabled'] = !empty($row['enabled']);
        $members = [];
        $memberIds = [];
        foreach ($this->factory->tenant('page_group_members', $ctx)->filter(
            [['page_group_id', '=', (string) $row['id']]],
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

        return $row;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
