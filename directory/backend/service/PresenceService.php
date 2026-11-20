<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Presence\PresenceBlfMirror;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class PresenceService implements PresenceBlfMirror
{
    public const STATES = ['available', 'away', 'busy', 'dnd', 'offline'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly AuthSession $session,
        private readonly Authorizer $authorizer,
        private readonly UserExtensionScope $scope,
        private readonly PresenceBus $bus,
        private readonly PresenceTelephony $telephony,
        private readonly TenantLookup $tenants,
        private readonly DirectoryFavoritesService $favorites,
        private readonly AppLogger $log,
        private readonly ?QueueMembership $membership = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function me(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $ext = $this->requireOwnExtension();

        return $this->snapshotForExtension((string) $ext['id'], (string) $ext['number']);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function setMine(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $ext = $this->requireOwnExtension();

        return $this->setForExtension((string) $ext['id'], (string) $ext['number'], $payload, 'user');
    }

    /**
     * Batch for Favorites BLF (max 40) - current tenant only.
     *
     * @param list<string> $extensionIds
     * @return list<array<string, mixed>>
     */
    public function batch(array $extensionIds): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $ctx = $this->current->requireTenant();
        $ids = [];
        foreach ($extensionIds as $id) {
            $id = strtoupper(trim((string) $id));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        $ids = array_slice(array_keys($ids), 0, Module::FAVORITES_BLF_SLICE);
        $out = [];
        foreach ($ids as $id) {
            $row = $this->factory->tenant('extensions_extensions', $ctx)->find($id);
            if ($row === null) {
                continue;
            }
            $out[] = $this->snapshotForExtension($id, (string) $row['number']);
        }

        return $out;
    }

    /**
     * Watch set for portal WSS: own extension + Favorites BLF slice extension ids.
     *
     * @return array{tenant_id: string, extension_ids: list<string>, own_extension_id: ?string}
     */
    public function watchSet(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $tenantId = $this->current->requireTenant()->tenantId();
        $own = null;
        try {
            $ext = $this->requireOwnExtension();
            $own = (string) $ext['id'];
        } catch (NotFoundException | ValidationException) {
            $own = null;
        }
        $favIds = $this->favorites->blfWatchExtensionIds();
        $ids = [];
        if ($own !== null) {
            $ids[$own] = true;
        }
        foreach ($favIds as $eid) {
            $eid = strtoupper($eid);
            if ($eid !== '') {
                $ids[$eid] = true;
            }
        }
        $list = array_slice(array_keys($ids), 0, Module::FAVORITES_BLF_SLICE + ($own !== null ? 1 : 0));

        return [
            'tenant_id' => $tenantId,
            'extension_ids' => $list,
            'own_extension_id' => $own,
        ];
    }

    /**
     * Queues this session may receive live snapshots for. * means every queue in the tenant.
     * Supervisors (desk supervisor/both on any queue) get * so wallboard/TV matches desk WebSocket.
     *
     * @return list<string>
     */
    private function ticketQueueIds(): array
    {
        if ($this->membership === null) {
            return [];
        }
        try {
            $identity = $this->session->requireIdentity();
            $ctx = $this->current->requireTenant();
            $ext = $this->membership->extensionIdForUser($ctx, $identity->id);
            if ($ext === null) {
                return [];
            }
            $ids = [];
            $supervises = false;
            foreach ($this->membership->desksForExtension($ctx, $ext) as $row) {
                $id = (string) ($row['queue_id'] ?? '');
                if ($id !== '') {
                    $ids[$id] = true;
                }
                $desk = (string) ($row['desk'] ?? 'agent');
                if ($desk === 'supervisor' || $desk === 'both') {
                    $supervises = true;
                }
            }
            if ($supervises) {
                return ['*'];
            }

            return array_keys($ids);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Own + Favorites BLF, plus agents on queues this session supervises (for tile talk state).
     *
     * @param array{extension_ids: list<string>} $watch
     * @return list<string>
     */
    private function ticketExtensionIds(array $watch): array
    {
        $ids = [];
        foreach ($watch['extension_ids'] as $id) {
            $id = strtoupper(trim((string) $id));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if ($this->membership === null) {
            return array_slice(array_keys($ids), 0, 400);
        }
        try {
            $ctx = $this->current->requireTenant();
            $own = $this->membership->extensionIdForUser($ctx, $this->session->requireIdentity()->id);
            if ($own === null) {
                return array_slice(array_keys($ids), 0, 400);
            }
            foreach ($this->membership->desksForExtension($ctx, $own) as $row) {
                $desk = (string) ($row['desk'] ?? 'agent');
                if ($desk !== 'supervisor' && $desk !== 'both') {
                    continue;
                }
                $queueId = (string) ($row['queue_id'] ?? '');
                if ($queueId === '') {
                    continue;
                }
                foreach ($this->membership->members($ctx, $queueId) as $member) {
                    $eid = strtoupper(trim((string) ($member['extension_id'] ?? '')));
                    if ($eid !== '') {
                        $ids[$eid] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // Keep Favorites + own.
        }

        return array_slice(array_keys($ids), 0, 400);
    }

    /**
     * Ensure Redis presence keys exist for ticket watch set (portal-events mget).
     *
     * @param list<string> $extensionIds
     */
    private function warmTicketSnapshots(array $extensionIds): void
    {
        if ($extensionIds === []) {
            return;
        }
        try {
            $ctx = $this->current->requireTenant();
            foreach (array_slice($extensionIds, 0, 400) as $id) {
                $row = $this->factory->tenant('extensions_extensions', $ctx)->find($id);
                if ($row === null) {
                    continue;
                }
                $this->snapshotForExtension($id, (string) $row['number']);
            }
        } catch (\Throwable) {
            // Ticket still works; cold agents stay offline until first publish.
        }
    }

    /**
     * Embed presence snapshots on BLF-eligible Favorites (≤40).
     *
     * @param array{
     *   items: list<array<string, mixed>>,
     *   count: int,
     *   soft_cap: int,
     *   hard_cap: int,
     *   blf_slice: int,
     *   warn_soft: bool
     * } $list
     * @return array<string, mixed>
     */
    public function enrichFavorites(array $list): array
    {
        $ids = [];
        foreach ($list['items'] as $item) {
            if (empty($item['blf_eligible'])) {
                continue;
            }
            $contact = $item['contact'] ?? null;
            if (!is_array($contact) || ($contact['kind'] ?? '') !== 'internal') {
                continue;
            }
            $eid = (string) ($contact['extension_id'] ?? '');
            if ($eid !== '') {
                $ids[] = $eid;
            }
        }
        $byId = [];
        foreach ($this->batch($ids) as $snap) {
            $byId[(string) $snap['extension_id']] = $snap;
        }
        foreach ($list['items'] as $i => $item) {
            $list['items'][$i]['presence'] = null;
            if (empty($item['blf_eligible'])) {
                continue;
            }
            $contact = $item['contact'] ?? null;
            if (!is_array($contact) || ($contact['kind'] ?? '') !== 'internal') {
                continue;
            }
            $eid = (string) ($contact['extension_id'] ?? '');
            $list['items'][$i]['presence'] = $byId[$eid] ?? null;
        }

        return $list;
    }

    /**
     * Issue a short-lived ticket for the portal events WebSocket (stored in Redis via bus cache key).
     *
     * @return array{ticket: string, expires_in: int, ws_path: string}
     */
    public function issueTicket(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'directory.read');
        $watch = $this->watchSet();
        $ticket = bin2hex(random_bytes(24));
        $ids = $this->ticketExtensionIds($watch);
        $payload = [
            'tenant_id' => $watch['tenant_id'],
            'user_id' => $this->session->requireIdentity()->id,
            'extension_ids' => $ids,
            'own_extension_id' => $watch['own_extension_id'],
            'queue_ids' => $this->ticketQueueIds(),
        ];
        $this->bus->putTicket($ticket, $payload, 60);
        // Warm Redis so portal-events presence.snapshot includes supervised agents.
        $this->warmTicketSnapshots($ids);

        return [
            'ticket' => $ticket,
            'expires_in' => 60,
            'ws_path' => '/api/v1/portal/events/ws',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function setForExtension(string $extensionId, string $number, array $payload, string $source): array
    {
        $state = strtolower(trim((string) ($payload['state'] ?? 'available')));
        if (!in_array($state, self::STATES, true)) {
            throw new ValidationException(['state' => ['invalid']]);
        }
        $label = $this->nullableTrim($payload['custom_label'] ?? null, 64);
        $note = $this->nullableTrim($payload['note'] ?? null, 255);
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        $records = $this->factory->tenant('directory_extension_presence', $ctx);
        $existing = $records->where(['extension_id' => $extensionId]);
        if ($existing === []) {
            $records->insert([
                'extension_id' => $extensionId,
                'state' => $state,
                'custom_label' => $label,
                'note' => $note,
                'source' => $source,
            ]);
        } else {
            $records->update((string) $existing[0]['id'], [
                'state' => $state,
                'custom_label' => $label,
                'note' => $note,
                'source' => $source,
            ]);
        }
        $snap = $this->snapshotForExtension($extensionId, $number);
        $slug = $this->tenantSlug($tenantId);
        if ($slug !== null) {
            $this->telephony->publishDeviceState($slug, $number, $state);
        }
        $this->bus->publish($tenantId, [
            'topic' => 'presence.update',
            'tenant_id' => $tenantId,
            'extension_id' => $extensionId,
            'number' => $number,
            'state' => (string) ($snap['state'] ?? $state),
            'talk' => (string) ($snap['talk'] ?? 'idle'),
            'custom_label' => $label,
            'note' => $note,
            'source' => (string) ($snap['source'] ?? $source),
        ]);
        $this->log->info('Directory', 'presence.set', 'Presence ' . $state . ' for ' . $number);

        return $snap;
    }

    public function mirrorAfterFeatureChange(
        string $tenantId,
        string $extensionId,
        string $extensionNumber,
        bool $dnd,
    ): void {
        if ($tenantId === '' || $extensionId === '' || $extensionNumber === '') {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $snap = $this->snapshotInTenant($ctx, $extensionId, $extensionNumber, $dnd);
        $this->bus->publish($tenantId, array_merge($snap, [
            'topic' => 'presence.update',
            'tenant_id' => $tenantId,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotForExtension(string $extensionId, string $number): array
    {
        return $this->snapshotInTenant($this->current->requireTenant(), $extensionId, $number, null);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotInTenant(
        TenantContext $ctx,
        string $extensionId,
        string $number,
        ?bool $featureDnd,
    ): array {
        $tenantId = $ctx->tenantId();
        $extensionId = strtoupper($extensionId);
        $cached = $this->bus->cached($tenantId, $extensionId);
        $rows = $this->factory->tenant('directory_extension_presence', $ctx)->where(['extension_id' => $extensionId]);
        if ($rows === []) {
            $snap = [
                'tenant_id' => $tenantId,
                'extension_id' => $extensionId,
                'number' => $number,
                'state' => 'available',
                'custom_label' => null,
                'note' => null,
                'source' => 'system',
                'talk' => 'idle',
            ];
        } else {
            $row = $rows[0];
            $snap = [
                'tenant_id' => $tenantId,
                'extension_id' => $extensionId,
                'number' => $number,
                'state' => (string) $row['state'],
                'custom_label' => $row['custom_label'] ?? null,
                'note' => $row['note'] ?? null,
                'source' => (string) ($row['source'] ?? 'user'),
                'updated_at' => $row['updated_at'] ?? null,
                'talk' => 'idle',
            ];
        }
        $dndOn = $featureDnd;
        if ($dndOn === null) {
            $ext = $this->factory->tenant('extensions_extensions', $ctx)->find($extensionId);
            $dndOn = $ext !== null && (int) ($ext['dnd'] ?? 0) === 1;
        }
        if ($dndOn) {
            $snap['state'] = 'dnd';
        }
        if ($cached !== null && ($cached['source'] ?? '') === 'call') {
            $talk = (string) ($cached['talk'] ?? 'inuse');
            $snap['declared_state'] = (string) ($snap['state'] ?? 'available');
            $snap['declared_source'] = (string) ($snap['source'] ?? 'system');
            $snap['state'] = 'busy';
            $snap['talk'] = $talk !== '' ? $talk : 'inuse';
            $snap['source'] = 'call';
            if (($cached['custom_label'] ?? null) !== null && ($snap['custom_label'] ?? null) === null) {
                $snap['custom_label'] = $cached['custom_label'];
            }

            return $snap;
        }
        if ($cached === null || ($cached['state'] ?? null) !== $snap['state'] || ($cached['talk'] ?? 'idle') !== 'idle') {
            $this->bus->cache($tenantId, $extensionId, $snap);
        }

        return $snap;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireOwnExtension(): array
    {
        $userId = $this->session->requireIdentity()->id;
        $ids = $this->scope->linkedExtensionIds($userId);
        if ($ids === []) {
            throw new NotFoundException('No extension linked');
        }
        $row = $this->factory->tenant('extensions_extensions', $this->current->requireTenant())->find($ids[0]);
        if ($row === null) {
            throw new NotFoundException('Extension not found');
        }

        return $row;
    }

    private function tenantSlug(string $tenantId): ?string
    {
        foreach ($this->tenants->activeTenants() as $t) {
            if ((string) $t['id'] === $tenantId) {
                return (string) $t['slug'];
            }
        }

        return null;
    }

    private function nullableTrim(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        if (mb_strlen($s) > $max) {
            $s = mb_substr($s, 0, $max);
        }

        return $s;
    }
}
