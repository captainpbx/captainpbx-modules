<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Service;

use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ConferenceService
{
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
        private readonly AmiClient $ami,
        private readonly DeviceDirectory $devices,
        private readonly TenantMediaPaths $paths,
        private readonly ?ReservedDialNumbers $reservedNumbers = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listRooms(): array
    {
        $this->auth('conferences.read');

        return $this->listRoomsIn($this->current->requireTenant());
    }

    /** @return array<string, mixed> */
    public function getRoom(string $id): array
    {
        $this->auth('conferences.read');
        $row = $this->factory->tenant('conference_rooms', $this->current->requireTenant())->find($id);
        if ($row === null) {
            throw new NotFoundException('Conference room not found');
        }

        return $this->publicRoom($this->current->requireTenant(), $row);
    }

    /** @param array<string, mixed> $payload */
    public function createRoom(array $payload): array
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalizeRoom($ctx, $payload, null);
        $id = $this->factory->tenant('conference_rooms', $ctx)->insert($fields);
        $this->replaceAcl($ctx, $id, is_array($payload['acl'] ?? null) ? $payload['acl'] : []);
        $this->apply->markPending();
        $row = $this->factory->tenant('conference_rooms', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Conference room not found');
        }

        return $this->publicRoom($ctx, $row);
    }

    /** @param array<string, mixed> $payload */
    public function updateRoom(string $id, array $payload): array
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        $existing = $this->factory->tenant('conference_rooms', $ctx)->find($id);
        if ($existing === null) {
            throw new NotFoundException('Conference room not found');
        }
        $this->factory->tenant('conference_rooms', $ctx)->update($id, $this->normalizeRoom($ctx, $payload, $id));
        if (array_key_exists('acl', $payload) && is_array($payload['acl'])) {
            $this->replaceAcl($ctx, $id, $payload['acl']);
        }
        $this->apply->markPending();
        $row = $this->factory->tenant('conference_rooms', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Conference room not found');
        }

        return $this->publicRoom($ctx, $row);
    }

    public function deleteRoom(string $id): void
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('conference_rooms', $ctx)->find($id) === null) {
            throw new NotFoundException('Conference room not found');
        }
        foreach ($this->factory->tenant('conference_acl', $ctx)->where(['room_id' => $id]) as $acl) {
            $this->factory->tenant('conference_acl', $ctx)->delete((string) $acl['id']);
        }
        $this->factory->tenant('conference_rooms', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /** @return list<array<string, mixed>> */
    public function listDirectories(): array
    {
        $this->auth('conferences.read');
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('conference_directories', $ctx)->all() as $row) {
            $out[] = $this->publicDirectory($ctx, $row);
        }

        return $out;
    }

    /** @param array<string, mixed> $payload */
    public function saveDirectory(?string $id, array $payload): array
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalizeDirectory($ctx, $payload, $id);
        if ($id === null) {
            $id = $this->factory->tenant('conference_directories', $ctx)->insert($fields);
        } else {
            if ($this->factory->tenant('conference_directories', $ctx)->find($id) === null) {
                throw new NotFoundException('Conference directory not found');
            }
            $this->factory->tenant('conference_directories', $ctx)->update($id, $fields);
        }
        $this->apply->markPending();
        $row = $this->factory->tenant('conference_directories', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Conference directory not found');
        }

        return $this->publicDirectory($ctx, $row);
    }

    public function deleteDirectory(string $id): void
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('conference_directories', $ctx)->find($id) === null) {
            throw new NotFoundException('Conference directory not found');
        }
        $this->factory->tenant('conference_directories', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function saveAcl(string $roomId, array $rows): array
    {
        $this->auth('conferences.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('conference_rooms', $ctx)->find($roomId) === null) {
            throw new NotFoundException('Conference room not found');
        }
        $this->replaceAcl($ctx, $roomId, $rows);

        return $this->aclFor($ctx, $roomId);
    }

    /** @return array<string, mixed> */
    public function live(bool $portal = false): array
    {
        $this->authLive();
        $ctx = $this->current->requireTenant();
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $rooms = [];
        foreach ($this->visibleRooms($ctx, $portal) as $row) {
            $bridge = EndpointName::conferenceBridge($slug, (string) $row['number']);
            $members = [];
            foreach ($this->ami->conferenceList($bridge) as $m) {
                $members[] = $m;
            }
            $rooms[] = [
                'id' => (string) $row['id'],
                'number' => (string) $row['number'],
                'name' => (string) $row['name'],
                'locked' => false,
                'members' => $members,
                'can_manage' => $this->canManage($ctx, (string) $row['id']),
                'can_invite' => $this->canInvite($ctx, (string) $row['id']),
            ];
        }

        return ['rooms' => $rooms];
    }

    /** @param array<string, mixed> $payload */
    public function action(string $roomId, array $payload): array
    {
        $this->authLive();
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('conference_rooms', $ctx)->find($roomId);
        if ($row === null) {
            throw new NotFoundException('Conference room not found');
        }
        $op = strtolower(trim((string) ($payload['action'] ?? '')));
        if ($op === 'invite') {
            if (!$this->canInvite($ctx, $roomId)) {
                throw new ValidationException(['action' => ['forbidden']]);
            }

            return $this->invite($ctx, $row, trim((string) ($payload['extension_id'] ?? '')));
        }
        if (!$this->canManage($ctx, $roomId)) {
            throw new ValidationException(['action' => ['forbidden']]);
        }
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $bridge = EndpointName::conferenceBridge($slug, (string) $row['number']);
        $ok = match ($op) {
            'mute' => $this->ami->conferenceAction('ConfbridgeMute', [
                'Conference' => $bridge,
                'Channel' => (string) ($payload['channel'] ?? ''),
            ]),
            'unmute' => $this->ami->conferenceAction('ConfbridgeUnmute', [
                'Conference' => $bridge,
                'Channel' => (string) ($payload['channel'] ?? ''),
            ]),
            'kick' => $this->ami->conferenceAction('ConfbridgeKick', [
                'Conference' => $bridge,
                'Channel' => (string) ($payload['channel'] ?? ''),
            ]),
            'lock' => $this->ami->conferenceAction('ConfbridgeLock', ['Conference' => $bridge]),
            'unlock' => $this->ami->conferenceAction('ConfbridgeUnlock', ['Conference' => $bridge]),
            default => throw new ValidationException(['action' => ['unknown']]),
        };

        return ['ok' => $ok, 'action' => $op];
    }

    /** @return array<string, mixed> */
    public function report(array $query): array
    {
        $this->auth('conferences.read');
        $ctx = $this->current->requireTenant();
        $this->reconcileLive($ctx);
        $from = $this->stamp((string) ($query['from'] ?? ''), false);
        $to = $this->stamp((string) ($query['to'] ?? ''), true);
        $roomId = trim((string) ($query['room_id'] ?? ''));
        $participants = [];
        foreach ($this->factory->tenant('conference_participants', $ctx)->all() as $p) {
            $sid = (string) ($p['session_id'] ?? '');
            if ($sid === '') {
                continue;
            }
            $participants[$sid] = ($participants[$sid] ?? 0) + 1;
        }
        $items = [];
        foreach ($this->factory->tenant('conference_sessions', $ctx)->all() as $row) {
            $start = $this->stamp((string) ($row['started_at'] ?? ''), false);
            if ($from !== '' && $start !== '' && $start < $from) {
                continue;
            }
            if ($to !== '' && $start !== '' && $start > $to) {
                continue;
            }
            $rid = (string) ($row['room_id'] ?? '');
            if ($roomId !== '' && $rid !== $roomId) {
                continue;
            }
            $id = (string) $row['id'];
            $ended = (string) ($row['ended_at'] ?? '');
            $items[] = [
                'id' => $id,
                'room_id' => $rid !== '' ? $rid : null,
                'room_number' => (string) ($row['room_number'] ?? ''),
                'room_name' => (string) ($row['room_name'] ?? ''),
                'started_at' => $row['started_at'] ?? null,
                'ended_at' => $ended !== '' ? $row['ended_at'] : null,
                'duration_seconds' => $this->sessionSeconds($start, $ended),
                'peak' => (int) ($row['peak'] ?? 0),
                'participants' => $participants[$id] ?? 0,
                'open' => $ended === '',
                'has_mix' => trim((string) ($row['recording_relative'] ?? '')) !== '',
                'stream_url' => trim((string) ($row['recording_relative'] ?? '')) !== ''
                    ? '/api/v1/conferences/sessions/' . rawurlencode($id) . '/mix'
                    : null,
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['started_at'], (string) $a['started_at']));
        $byRoom = [];
        $peakMax = 0;
        $recorded = 0;
        $open = 0;
        $people = 0;
        foreach ($items as $row) {
            $peakMax = max($peakMax, (int) $row['peak']);
            $people += (int) $row['participants'];
            if (!empty($row['has_mix'])) {
                $recorded++;
            }
            if (!empty($row['open'])) {
                $open++;
            }
            $key = (string) ($row['room_id'] ?? $row['room_number']);
            if (!isset($byRoom[$key])) {
                $byRoom[$key] = [
                    'room_id' => $row['room_id'],
                    'room_number' => $row['room_number'],
                    'room_name' => $row['room_name'],
                    'sessions' => 0,
                    'peak' => 0,
                    'participants' => 0,
                    'recorded' => 0,
                    'open' => 0,
                ];
            }
            $byRoom[$key]['sessions']++;
            $byRoom[$key]['peak'] = max((int) $byRoom[$key]['peak'], (int) $row['peak']);
            $byRoom[$key]['participants'] += (int) $row['participants'];
            if (!empty($row['has_mix'])) {
                $byRoom[$key]['recorded']++;
            }
            if (!empty($row['open'])) {
                $byRoom[$key]['open']++;
            }
        }
        $rooms = [];
        foreach ($this->factory->tenant('conference_rooms', $ctx)->all() as $room) {
            $rooms[] = [
                'id' => (string) $room['id'],
                'number' => (string) ($room['number'] ?? ''),
                'name' => (string) ($room['name'] ?? ''),
            ];
        }

        return [
            'from' => $from,
            'to' => $to,
            'kpis' => [
                'sessions' => count($items),
                'open' => $open,
                'rooms' => count($byRoom),
                'peak' => $peakMax,
                'recorded' => $recorded,
                'participants' => $people,
            ],
            'rooms' => $rooms,
            'by_room' => array_values($byRoom),
            'items' => array_slice($items, 0, 200),
        ];
    }

    /** @return array{path: string, mime: string, filename: string} */
    public function streamMix(string $sessionId): array
    {
        $this->auth('conferences.read');
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('conference_sessions', $ctx)->find($sessionId);
        if ($row === null) {
            throw new NotFoundException('Conference session not found');
        }
        $roomId = (string) ($row['room_id'] ?? '');
        if ($roomId !== '' && !$this->canListenMix($ctx, $roomId)) {
            throw new ValidationException(['mix' => ['forbidden']]);
        }
        $rel = ltrim((string) ($row['recording_relative'] ?? ''), '/');
        if ($rel === '') {
            throw new NotFoundException('Conference mix not found');
        }
        $full = $this->paths->assertUnder($this->paths->recordingsDir($ctx->tenantId()), $this->paths->recordingsDir($ctx->tenantId()) . '/' . $rel);
        if (!is_file($full)) {
            throw new NotFoundException('Conference mix not found');
        }

        return ['path' => $full, 'mime' => 'audio/wav', 'filename' => basename($full)];
    }

    /** @return list<array{id: string, name: string, asterisk_class: string}> */
    public function mohOptions(): array
    {
        return $this->moh->listClasses($this->current->requireTenant());
    }

    /** @return list<array{id: string, name: string, status: string}> */
    public function promptOptions(): array
    {
        return $this->prompts->listReady($this->current->requireTenant());
    }

    /**
     * @return list<array{tenant_slug: string, context: TenantContext, rooms: list<array<string, mixed>>, directories: list<array<string, mixed>>}>
     */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'rooms' => $this->factory->tenant('conference_rooms', $ctx)->all(),
                'directories' => $this->factory->tenant('conference_directories', $ctx)->all(),
            ];
        }

        return $out;
    }

    private function auth(string $perm): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $perm);
    }

    private function authLive(): void
    {
        $id = $this->session->requireIdentity();
        if ($this->authorizer->can($id, 'conferences.read') || $this->authorizer->can($id, 'portal.read')) {
            return;
        }
        $this->authorizer->authorize($id, 'conferences.read');
    }

    private function isAdminWriter(): bool
    {
        return $this->authorizer->can($this->session->requireIdentity(), 'conferences.write');
    }

    private function canManage(TenantContext $ctx, string $roomId): bool
    {
        if ($this->isAdminWriter()) {
            return true;
        }
        foreach ($this->myAcl($ctx, $roomId) as $row) {
            if (!empty($row['can_manage'])) {
                return true;
            }
        }

        return false;
    }

    private function canInvite(TenantContext $ctx, string $roomId): bool
    {
        if ($this->isAdminWriter()) {
            return true;
        }
        foreach ($this->myAcl($ctx, $roomId) as $row) {
            if (!empty($row['can_invite']) || !empty($row['can_manage'])) {
                return true;
            }
        }

        return false;
    }

    private function canListenMix(TenantContext $ctx, string $roomId): bool
    {
        if ($this->isAdminWriter() || $this->authorizer->can($this->session->requireIdentity(), 'conferences.read')) {
            return true;
        }
        foreach ($this->myAcl($ctx, $roomId) as $row) {
            if (!empty($row['can_listen_mix']) || !empty($row['can_manage'])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private function myAcl(TenantContext $ctx, string $roomId): array
    {
        $uid = $this->session->requireIdentity()->id;

        return $this->factory->tenant('conference_acl', $ctx)->where(['room_id' => $roomId, 'user_id' => $uid]);
    }

    /** @return list<array<string, mixed>> */
    private function visibleRooms(TenantContext $ctx, bool $portal = false): array
    {
        $all = $this->factory->tenant('conference_rooms', $ctx)->filter([['enabled', '=', 1]], 'number');
        // Live board is occupancy. Kick/mute/invite stay on ACL or conferences.write.
        if ($portal || $this->isAdminWriter() || $this->authorizer->can($this->session->requireIdentity(), 'conferences.read')) {
            return $all;
        }
        $uid = $this->session->requireIdentity()->id;
        $ok = [];
        foreach ($this->factory->tenant('conference_acl', $ctx)->where(['user_id' => $uid]) as $acl) {
            $ok[(string) $acl['room_id']] = true;
        }

        return array_values(array_filter($all, static fn (array $r): bool => isset($ok[(string) $r['id']])));
    }

    /**
     * @param array<string, mixed> $room
     * @return array<string, mixed>
     */
    private function invite(TenantContext $ctx, array $room, string $extensionId): array
    {
        if ($extensionId === '') {
            throw new ValidationException(['extension_id' => ['required']]);
        }
        $ext = $this->extensions->findInCurrentTenant($extensionId);
        if ($ext === null) {
            throw new ValidationException(['extension_id' => ['missing']]);
        }
        $endpoint = null;
        foreach ($this->devices->forExtension($extensionId) as $device) {
            $ep = trim((string) ($device['endpoint'] ?? $device['sip_username'] ?? ''));
            if ($ep !== '') {
                $endpoint = $ep;
                break;
            }
        }
        if ($endpoint === null) {
            throw new ValidationException(['extension_id' => ['no_phone']]);
        }
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $num = (string) $room['number'];
        $ok = $this->ami->originateApplication([
            'channel' => 'PJSIP/' . $endpoint,
            'application' => 'ConfBridge',
            'data' => EndpointName::conferenceBridge($slug, $num)
                . ',' . EndpointName::conferenceProfile($slug, $num, 'bridge')
                . ',' . EndpointName::conferenceProfile($slug, $num, 'user'),
            'callerid' => 'Conference ' . $num,
            'timeout' => 25000,
        ]);

        return ['ok' => $ok, 'action' => 'invite'];
    }

    /** @return list<array<string, mixed>> */
    private function listRoomsIn(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant('conference_rooms', $ctx)->all() as $row) {
            $out[] = $this->publicRoom($ctx, $row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRoom(TenantContext $ctx, array $row): array
    {
        $id = (string) $row['id'];
        $closed = new DestinationRef(
            (string) ($row['dest_closed_type'] ?? 'hangup'),
            isset($row['dest_closed_id']) && $row['dest_closed_id'] !== null && (string) $row['dest_closed_id'] !== ''
                ? (string) $row['dest_closed_id'] : null,
            isset($row['dest_closed_arg']) && is_string($row['dest_closed_arg']) ? $row['dest_closed_arg'] : null,
        );

        return [
            'id' => $id,
            'number' => (string) ($row['number'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'user_pin' => (string) ($row['user_pin'] ?? ''),
            'admin_pin' => (string) ($row['admin_pin'] ?? ''),
            'leader_wait' => !empty($row['leader_wait']),
            'end_when_leader_leaves' => !empty($row['end_when_leader_leaves']),
            'mute_on_join' => !empty($row['mute_on_join']),
            'quiet' => !empty($row['quiet']),
            'announce_join_leave' => !empty($row['announce_join_leave']),
            'announce_user_count' => !empty($row['announce_user_count']),
            'drop_silence' => !empty($row['drop_silence']),
            'max_users' => (int) ($row['max_users'] ?? 0),
            'moh_class_id' => $row['moh_class_id'] ?? null,
            'join_prompt_id' => $row['join_prompt_id'] ?? null,
            'allow_menu' => !empty($row['allow_menu']),
            'record_mix' => !empty($row['record_mix']),
            'window_enabled' => !empty($row['window_enabled']),
            'window_timespec' => (string) ($row['window_timespec'] ?? ''),
            'dest_closed_type' => $closed->type,
            'dest_closed_id' => $closed->id,
            'dest_closed_arg' => $closed->arg,
            'dest_closed_label' => $this->destinations->labelFor($ctx, $closed),
            'enabled' => !empty($row['enabled']),
            'acl' => $this->aclFor($ctx, $id),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicDirectory(TenantContext $ctx, array $row): array
    {
        $invalid = new DestinationRef(
            (string) ($row['dest_invalid_type'] ?? 'hangup'),
            isset($row['dest_invalid_id']) && $row['dest_invalid_id'] !== null && (string) $row['dest_invalid_id'] !== ''
                ? (string) $row['dest_invalid_id'] : null,
            isset($row['dest_invalid_arg']) && is_string($row['dest_invalid_arg']) ? $row['dest_invalid_arg'] : null,
        );

        return [
            'id' => (string) $row['id'],
            'number' => (string) ($row['number'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'greeting_prompt_id' => $row['greeting_prompt_id'] ?? null,
            'digits' => max(2, min(8, (int) ($row['digits'] ?? 4))),
            'dest_invalid_type' => $invalid->type,
            'dest_invalid_id' => $invalid->id,
            'dest_invalid_arg' => $invalid->arg,
            'dest_invalid_label' => $this->destinations->labelFor($ctx, $invalid),
            'enabled' => !empty($row['enabled']),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function aclFor(TenantContext $ctx, string $roomId): array
    {
        $out = [];
        foreach ($this->factory->tenant('conference_acl', $ctx)->where(['room_id' => $roomId]) as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'user_id' => (string) $row['user_id'],
                'can_manage' => !empty($row['can_manage']),
                'can_invite' => !empty($row['can_invite']),
                'can_listen_mix' => !empty($row['can_listen_mix']),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizeRoom(TenantContext $ctx, array $payload, ?string $id): array
    {
        $number = preg_replace('/\D/', '', (string) ($payload['number'] ?? '')) ?? '';
        if (strlen($number) < 2 || strlen($number) > 8) {
            throw new ValidationException(['number' => ['2–8 digits']]);
        }
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $this->assertNumberFree($ctx, $number, $id, null);
        $userPin = preg_replace('/\D/', '', (string) ($payload['user_pin'] ?? '')) ?? '';
        $adminPin = preg_replace('/\D/', '', (string) ($payload['admin_pin'] ?? '')) ?? '';
        if ($adminPin !== '' && $adminPin === $userPin) {
            throw new ValidationException(['admin_pin' => ['must_differ']]);
        }
        if (!empty($payload['leader_wait']) && $adminPin === '') {
            throw new ValidationException(['admin_pin' => ['required']]);
        }
        $max = max(0, min(50, (int) ($payload['max_users'] ?? 0)));
        $closed = $this->dest($ctx, $payload, 'dest_closed', 'hangup');
        $window = trim((string) ($payload['window_timespec'] ?? ''));
        if (strlen($window) > 128) {
            throw new ValidationException(['window_timespec' => ['too_long']]);
        }

        return [
            'number' => $number,
            'name' => mb_substr($name, 0, 128),
            'user_pin' => $userPin !== '' ? $userPin : null,
            'admin_pin' => $adminPin !== '' ? $adminPin : null,
            'leader_wait' => !empty($payload['leader_wait']) ? 1 : 0,
            'end_when_leader_leaves' => !empty($payload['end_when_leader_leaves']) ? 1 : 0,
            'mute_on_join' => !empty($payload['mute_on_join']) ? 1 : 0,
            'quiet' => !empty($payload['quiet']) ? 1 : 0,
            'announce_join_leave' => !empty($payload['announce_join_leave']) ? 1 : 0,
            'announce_user_count' => !empty($payload['announce_user_count']) ? 1 : 0,
            'drop_silence' => !empty($payload['drop_silence']) ? 1 : 0,
            'max_users' => $max,
            'moh_class_id' => $this->optId($payload['moh_class_id'] ?? null),
            'join_prompt_id' => $this->optId($payload['join_prompt_id'] ?? null),
            'allow_menu' => array_key_exists('allow_menu', $payload) ? (!empty($payload['allow_menu']) ? 1 : 0) : 1,
            'record_mix' => !empty($payload['record_mix']) ? 1 : 0,
            'window_enabled' => !empty($payload['window_enabled']) ? 1 : 0,
            'window_timespec' => $window !== '' ? $window : null,
            'dest_closed_type' => $closed->type,
            'dest_closed_id' => $closed->id,
            'dest_closed_arg' => $closed->arg,
            'enabled' => array_key_exists('enabled', $payload) ? (!empty($payload['enabled']) ? 1 : 0) : 1,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizeDirectory(TenantContext $ctx, array $payload, ?string $id): array
    {
        $number = preg_replace('/\D/', '', (string) ($payload['number'] ?? '')) ?? '';
        if (strlen($number) < 2 || strlen($number) > 8) {
            throw new ValidationException(['number' => ['2–8 digits']]);
        }
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $this->assertNumberFree($ctx, $number, null, $id);
        $invalid = $this->dest($ctx, $payload, 'dest_invalid', 'hangup');

        return [
            'number' => $number,
            'name' => mb_substr($name, 0, 128),
            'greeting_prompt_id' => $this->optId($payload['greeting_prompt_id'] ?? null),
            'digits' => max(2, min(8, (int) ($payload['digits'] ?? 4))),
            'dest_invalid_type' => $invalid->type,
            'dest_invalid_id' => $invalid->id,
            'dest_invalid_arg' => $invalid->arg,
            'enabled' => array_key_exists('enabled', $payload) ? (!empty($payload['enabled']) ? 1 : 0) : 1,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dest(TenantContext $ctx, array $payload, string $prefix, string $fallback): DestinationRef
    {
        $ref = new DestinationRef(
            (string) ($payload[$prefix . '_type'] ?? $fallback),
            isset($payload[$prefix . '_id']) && is_string($payload[$prefix . '_id']) && $payload[$prefix . '_id'] !== ''
                ? $payload[$prefix . '_id'] : null,
            isset($payload[$prefix . '_arg']) && is_string($payload[$prefix . '_arg']) ? $payload[$prefix . '_arg'] : null,
        );
        if (!$this->destinations->exists($ctx, $ref)) {
            throw new ValidationException([$prefix => ['invalid']]);
        }

        return $ref;
    }

    private function assertNumberFree(TenantContext $ctx, string $number, ?string $exceptRoom, ?string $exceptDir): void
    {
        $this->reservedNumbers?->assertFree($ctx, $number, 'number');
        if ($this->extensions->idByNumber($ctx->tenantId(), $number) !== null) {
            throw new ValidationException(['number' => ['taken']]);
        }
        foreach ($this->factory->tenant('conference_rooms', $ctx)->where(['number' => $number]) as $row) {
            if ((string) $row['id'] !== (string) $exceptRoom) {
                throw new ValidationException(['number' => ['taken']]);
            }
        }
        foreach ($this->factory->tenant('conference_directories', $ctx)->where(['number' => $number]) as $row) {
            if ((string) $row['id'] !== (string) $exceptDir) {
                throw new ValidationException(['number' => ['taken']]);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function replaceAcl(TenantContext $ctx, string $roomId, array $rows): void
    {
        foreach ($this->factory->tenant('conference_acl', $ctx)->where(['room_id' => $roomId]) as $old) {
            $this->factory->tenant('conference_acl', $ctx)->delete((string) $old['id']);
        }
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = trim((string) ($row['user_id'] ?? ''));
            if ($uid === '' || isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $this->factory->tenant('conference_acl', $ctx)->insert([
                'room_id' => $roomId,
                'user_id' => $uid,
                'can_manage' => !empty($row['can_manage']) ? 1 : 0,
                'can_invite' => !empty($row['can_invite']) ? 1 : 0,
                'can_listen_mix' => !empty($row['can_listen_mix']) ? 1 : 0,
            ]);
        }
    }

    /** Fold current AMI occupancy into open sessions so Analytics matches Live. */
    private function reconcileLive(TenantContext $ctx): void
    {
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        if ($slug === '') {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        foreach ($this->factory->tenant('conference_rooms', $ctx)->filter([['enabled', '=', 1]], 'number') as $row) {
            $num = preg_replace('/\D/', '', (string) ($row['number'] ?? '')) ?? '';
            if ($num === '') {
                continue;
            }
            $bridge = EndpointName::conferenceBridge($slug, $num);
            $members = $this->ami->conferenceList($bridge);
            if ($members === []) {
                continue;
            }
            $open = $this->openSessionId($ctx, $bridge, $num);
            if ($open === null) {
                try {
                    $open = $this->factory->tenant('conference_sessions', $ctx)->insert([
                        'room_id' => $row['id'] ?? null,
                        'room_number' => $num,
                        'room_name' => (string) ($row['name'] ?? $num),
                        'started_at' => $now,
                        'ended_at' => null,
                        'peak' => count($members),
                        'recording_relative' => null,
                        'asterisk_conference' => $bridge,
                    ]);
                } catch (\Throwable) {
                    $open = $this->openSessionId($ctx, $bridge, $num);
                }
            }
            if ($open === null || $open === '') {
                continue;
            }
            foreach ($members as $m) {
                $uid = trim((string) ($m['uniqueid'] ?? $m['channel'] ?? ''));
                if ($uid === '') {
                    continue;
                }
                $uid = mb_substr($uid, 0, 80);
                $existing = $this->factory->tenant('conference_participants', $ctx)->where([
                    'session_id' => $open,
                    'uniqueid' => $uid,
                ]);
                if ($existing !== []) {
                    continue;
                }
                try {
                    $this->factory->tenant('conference_participants', $ctx)->insert([
                        'session_id' => $open,
                        'linkedid' => null,
                        'uniqueid' => $uid,
                        'caller' => mb_substr(trim((string) ($m['caller_number'] ?? '')), 0, 64) ?: null,
                        'role' => !empty($m['admin']) ? 'admin' : 'user',
                        'joined_at' => $now,
                        'left_at' => null,
                        'talk_seconds' => 0,
                    ]);
                } catch (\Throwable) {
                }
            }
            $session = $this->factory->tenant('conference_sessions', $ctx)->find($open);
            if ($session !== null) {
                $peak = max((int) ($session['peak'] ?? 0), count($members));
                $this->factory->tenant('conference_sessions', $ctx)->update($open, ['peak' => $peak]);
            }
        }
    }

    private function openSessionId(TenantContext $ctx, string $bridge, string $number): ?string
    {
        $best = null;
        $bestStart = '';
        foreach ($this->factory->tenant('conference_sessions', $ctx)->all() as $row) {
            if ((string) ($row['ended_at'] ?? '') !== '') {
                continue;
            }
            $match = ($bridge !== '' && (string) ($row['asterisk_conference'] ?? '') === $bridge)
                || ($number !== '' && (string) ($row['room_number'] ?? '') === $number);
            if (!$match) {
                continue;
            }
            $start = (string) ($row['started_at'] ?? '');
            if ($best === null || $start >= $bestStart) {
                $best = (string) $row['id'];
                $bestStart = $start;
            }
        }

        return $best;
    }

    private function stamp(string $value, bool $endOfDay): string
    {
        $value = trim(str_replace('T', ' ', $value));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $value, $m) === 1) {
            return $m[1] . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2})(?::(\d{2}))?/', $value, $m) === 1) {
            $sec = $m[2] ?? ($endOfDay ? '59' : '00');

            return $m[1] . ':' . $sec;
        }

        return $value;
    }

    private function sessionSeconds(string $start, string $end): int
    {
        if ($start === '') {
            return 0;
        }
        $from = strtotime($start);
        $to = $end !== '' ? strtotime($end) : time();
        if ($from === false || $to === false || $to < $from) {
            return 0;
        }

        return $to - $from;
    }

    private function optId(mixed $value): ?string
    {
        $id = is_string($value) ? trim($value) : '';

        return $id !== '' ? $id : null;
    }
}
