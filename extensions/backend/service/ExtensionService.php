<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Service;

use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Security\PortalHandoff;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionDialHints;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\VoicemailMailboxPort;

final class ExtensionService implements ExtensionLookup, ExtensionDialHints
{
    private const RECORD_MODES = ['no', 'yes', 'ondemand'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly DeviceDirectory $devices,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly TeamDirectory $teams,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly TransactionManager $tx,
        private readonly AppLogger $log,
        private readonly ApplyState $applyState,
        private readonly VoicemailMailboxPort $voicemail,
        private readonly PresenceTelephony $telephony,
        private readonly AmiClient $ami,
        private readonly PortalHandoff $portalHandoff,
        private readonly ?ReservedDialNumbers $reservedNumbers = null,
    ) {
    }

    /**
     * Issue a one-time portal open ticket for this extension's linked user.
     *
     * @return array{ticket: string, expires_in: int, open_path: string}
     */
    public function openPortal(string $id): array
    {
        $this->requireExtension($id);

        return $this->portalHandoff->issueForExtension($id);
    }

    public function needsApply(): bool
    {
        return $this->applyState->pending();
    }

    /**
     * Paginated list for the admin table. Does not load SIP registration or devices.
     *
     * @return array{
     *     extensions: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     page_count: int,
     *     next_number: string,
     *     teams: list<array{id: string, name: string, seed_key: string|null}>
     * }
     */
    public function listPage(int $page, int $perPage, string $q): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.read');
        $ctx = $this->current->requireTenant();
        $records = $this->factory->tenant('extensions_extensions', $ctx);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $q = trim($q);
        $columns = ['number', 'display_name', 'email', 'department', 'mobile'];
        $total = $records->pageCount($columns, $q);
        $pageCount = max(1, (int) ceil($total / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $rows = $records->page('number', $perPage, ($page - 1) * $perPage, $columns, $q, true);
        $ownerExtIds = [];
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->all() as $link) {
            if ((string) ($link['relation'] ?? '') === 'owner') {
                $ownerExtIds[(string) $link['extension_id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $list = $this->listRow($row);
            $deviceCount = count($this->devices->forExtension((string) $row['id']));
            $list['device_count'] = $deviceCount;
            $list['virtual'] = $deviceCount === 0;
            $list['has_portal_user'] = isset($ownerExtIds[(string) $row['id']]);
            $out[] = $list;
        }

        return [
            'extensions' => $out,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'page_count' => $pageCount,
            'next_number' => $this->nextFreeNumber($records),
            'teams' => $this->teams->listTeams(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.read');
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /**
     * @return array{used: int, max: int, remaining: int}
     */
    public function seats(): array
    {
        $ctx = $this->current->requireTenant();
        $license = $this->tenants->license($ctx->tenantId());
        $used = $this->factory->tenant('extensions_extensions', $ctx)->count();

        return [
            'used' => $used,
            'max' => $license['max_extensions'],
            'remaining' => max(0, $license['max_extensions'] - $used),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.read');

        return $this->publicRow($this->requireExtension($id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $ctx = $this->current->requireTenant();
        $this->assertExtensionCapacity($ctx);
        $number = trim((string) ($payload['number'] ?? ''));
        $name = trim((string) ($payload['display_name'] ?? $number));
        $this->validator->assert(['number' => $number, 'display_name' => $name], [
            'number' => ['required', 'string'],
            'display_name' => ['required', 'string'],
        ]);
        if (!preg_match('/^[0-9]{3,8}$/', $number)) {
            throw new ValidationException(['number' => ['format']]);
        }
        if ($this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number]) !== []) {
            throw new ValidationException(['number' => ['unique']]);
        }
        $this->reservedNumbers?->assertFree($ctx, $number, 'number');
        $fields = $this->profileFromPayload($payload, []);
        $virtual = $this->boolVal($payload['virtual'] ?? false)
            || (array_key_exists('create_device', $payload) && !$this->boolVal($payload['create_device']));
        $created = $this->tx->run(function () use ($ctx, $number, $name, $fields, $payload, $virtual, $touchApply): array {
            $id = $this->factory->tenant('extensions_extensions', $ctx)->insert([
                'number' => $number,
                'display_name' => $name,
                'status' => 'active',
                ...$fields,
            ]);
            $device = null;
            if (!$virtual) {
                $device = $this->devices->provisionPrimary($id, $number, [
                    'type' => (string) ($payload['device_type'] ?? 'desk_phone'),
                    'label' => $name . ' phone',
                    'transport' => (string) ($payload['transport'] ?? 'udp'),
                    'codecs' => (string) ($payload['codecs'] ?? 'ulaw,alaw,g722'),
                    'dtmf_mode' => (string) ($payload['dtmf_mode'] ?? 'rfc4733'),
                    'max_contacts' => (int) ($payload['max_contacts'] ?? 1),
                    'secret' => trim((string) ($payload['sip_secret'] ?? '')) !== ''
                        ? (string) $payload['sip_secret']
                        : $number,
                    'touch_apply' => $touchApply,
                    'direct_media' => $payload['direct_media'] ?? false,
                    'force_rport' => $payload['force_rport'] ?? true,
                    'rewrite_contact' => $payload['rewrite_contact'] ?? true,
                    'rtp_symmetric' => $payload['rtp_symmetric'] ?? true,
                ]);
            }
            $user = [];
            $createUser = !array_key_exists('create_user', $payload) || $this->boolVal($payload['create_user']);
            if ($createUser) {
                $user = $this->linkedUsers->provisionOwner($id, $number, $name, [
                    'username' => (string) ($payload['username'] ?? ''),
                    'password' => (string) ($payload['password'] ?? ''),
                    'email' => (string) ($payload['email'] ?? ''),
                    'role' => (string) ($payload['role'] ?? 'tenant_user'),
                ]);
            }
            $team = $this->assignTeam($payload, $user['user_id'] ?? null);
            if ($team !== []) {
                $this->factory->tenant('extensions_extensions', $ctx)->update($id, $team);
            }

            return ['id' => $id, 'device' => $device, 'user' => $user];
        });
        $this->log->info('Extensions', 'extension.create', 'Created extension ' . $number . ($virtual ? ' (virtual)' : ''));
        $this->syncVoicemail($created['id'], $fields, $payload, $touchApply);
        if ($touchApply) {
            $this->applyState->markPending();
            $out = $this->get($created['id']);
        } else {
            $out = [
                'id' => $created['id'],
                'number' => $number,
                'display_name' => $name,
                'vm_enabled' => !empty($fields['vm_enabled']),
                'vm_pin' => (string) ($fields['vm_pin'] ?? ''),
                'vm_email_mode' => $this->normalizeEmailMode($fields['vm_email_mode'] ?? 'off'),
                'vm_attach_format' => $this->normalizeAttachFormat($fields['vm_attach_format'] ?? 'wav'),
            ];
        }
        $out['sip_secret'] = $created['device']['sip_secret'] ?? null;
        $out['web_password'] = $created['user']['web_password'] ?? null;
        $out['virtual'] = $virtual;

        return $out;
    }

    /**
     * Express / bulk create a consecutive number range.
     *
     * @param array<string, mixed> $payload
     * @return array{extensions: list<array<string, mixed>>, count: int}
     */
    public function bulkCreate(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $ctx = $this->current->requireTenant();
        $start = (int) ($payload['start'] ?? 0);
        $end = isset($payload['end']) ? (int) $payload['end'] : 0;
        $count = isset($payload['count']) ? (int) $payload['count'] : 0;
        if ($end < $start && $count > 0) {
            $end = $start + $count - 1;
        }
        if ($start < 100 || $end < $start || $end > 99999999) {
            throw new ValidationException(['start' => ['invalid']]);
        }
        $wanted = $end - $start + 1;
        if ($wanted > 50) {
            throw new ValidationException(['count' => ['max']]);
        }
        $existing = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->pluck('number') as $number) {
            $existing[$number] = true;
        }
        $taken = [];
        foreach (range($start, $end) as $n) {
            $number = (string) $n;
            if (isset($existing[$number])) {
                $taken[] = $number;
            }
        }
        if ($taken !== []) {
            throw new ConflictException(
                'These numbers already exist in this tenant: ' . implode(', ', $taken) . '. Pick a free range.',
            );
        }
        $license = $this->tenants->license($ctx->tenantId());
        $left = max(0, $license['max_extensions'] - count($existing));
        if ($wanted > $left) {
            throw new ConflictException(sprintf(
                'This tenant has %d extension seat(s) left (limit %d). Shorten the range or raise the limit under Tenants.',
                $left,
                $license['max_extensions'],
            ));
        }
        $prefix = trim((string) ($payload['name_prefix'] ?? ''));
        $pinTemplate = trim((string) ($payload['vm_pin'] ?? ''));
        $sipTemplate = trim((string) ($payload['sip_secret'] ?? $payload['sip_password'] ?? ''));
        if ($sipTemplate === '') {
            $sipTemplate = '{number}';
        }
        $sipSameAsUser = $this->boolVal($payload['sip_same_as_user_password'] ?? $payload['sip_same_as_user'] ?? false);
        $vmEnabled = array_key_exists('vm_enabled', $payload)
            ? $this->boolVal($payload['vm_enabled'])
            : false;
        $vmEmailMode = $vmEnabled
            ? $this->normalizeEmailMode($payload['vm_email_mode'] ?? 'off')
            : 'off';
        $vmAttachFormat = $this->normalizeAttachFormat($payload['vm_attach_format'] ?? 'wav');
        $created = $this->tx->run(function () use ($start, $end, $prefix, $pinTemplate, $sipTemplate, $sipSameAsUser, $vmEnabled, $vmEmailMode, $vmAttachFormat): array {
            $out = [];
            foreach (range($start, $end) as $n) {
                $number = (string) $n;
                $name = $prefix === '' ? $number : trim($prefix . ' ' . $number);
                $sipSecret = $this->expandPinTemplate($sipTemplate, $number);
                $out[] = $this->create([
                    'number' => $number,
                    'display_name' => $name,
                    'username' => '',
                    'password' => $sipSameAsUser ? $sipSecret : '',
                    'sip_secret' => $sipSecret,
                    'vm_enabled' => $vmEnabled,
                    'vm_pin' => $vmEnabled ? $this->expandPinTemplate($pinTemplate === '' ? '{number}' : $pinTemplate, $number) : '',
                    'vm_email_mode' => $vmEmailMode,
                    'vm_attach_format' => $vmAttachFormat,
                ], false);
            }

            return $out;
        });
        $this->applyState->markPending();

        return ['extensions' => $created, 'count' => count($created)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $row = $this->requireExtension($id);
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['display_name'] ?? $row['display_name']));
        if ($name === '') {
            throw new ValidationException(['display_name' => ['required']]);
        }
        $patch = ['display_name' => $name, ...$this->profileFromPayload($payload, $row)];
        $owner = $this->linkedUsers->ownerForExtension($id);
        $team = $this->assignTeam($payload, isset($owner['id']) ? (string) $owner['id'] : null, $row);
        $patch = [...$patch, ...$team];
        $this->factory->tenant('extensions_extensions', $ctx)->update($id, $patch);
        $wasDnd = (int) ($row['dnd'] ?? 0) === 1;
        $nowDnd = (int) ($patch['dnd'] ?? 0) === 1;
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $number = (string) ($row['number'] ?? '');
        if ($wasDnd !== $nowDnd && $slug !== '' && $number !== '') {
            $this->telephony->publishDeviceState($slug, $number, $nowDnd ? 'dnd' : 'available');
        }
        $oldFwd = trim((string) ($row['fwd_always'] ?? ''));
        $newFwd = trim((string) ($patch['fwd_always'] ?? $oldFwd));
        if ($slug !== '' && $number !== '' && $oldFwd !== $newFwd) {
            $fam = EndpointName::callForwardFamily();
            $key = EndpointName::callForwardKey($slug, $number);
            if ($newFwd !== '' && preg_match('/^[0-9]{2,8}$/', $newFwd) === 1 && $newFwd !== $number) {
                $this->ami->databasePut($fam, $key, $newFwd);
            } else {
                $this->ami->databaseDel($fam, $key);
            }
        }
        if ($name !== (string) $row['display_name']) {
            $this->linkedUsers->syncDisplayName($id, $name);
        }
        $this->devices->updatePrimary($id, [
            'type' => $payload['device_type'] ?? null,
            'label' => $name . ' phone',
            'transport' => $payload['transport'] ?? null,
            'codecs' => $payload['codecs'] ?? null,
            'dtmf_mode' => $payload['dtmf_mode'] ?? null,
            'max_contacts' => $payload['max_contacts'] ?? null,
            'qualify_frequency' => $payload['qualify_frequency'] ?? null,
            'force_rport' => $payload['force_rport'] ?? null,
            'rewrite_contact' => $payload['rewrite_contact'] ?? null,
            'rtp_symmetric' => $payload['rtp_symmetric'] ?? null,
            'direct_media' => $payload['direct_media'] ?? null,
        ]);
        $this->applyOwnerPasswordUpdate($id, $payload);
        $this->syncVoicemail($id, $patch, $payload, $touchApply);
        if ($touchApply) {
            $this->applyState->markPending();
        }

        return $this->get($id);
    }

    /**
     * Old editors send the existing bulk {number} portal password on every Save.
     * Never 422 a SIP/profile update for that. Only apply a new password that
     * meets the normal length, or is exactly the current secret.
     *
     * @param array<string, mixed> $payload
     */
    private function applyOwnerPasswordUpdate(string $id, array $payload): void
    {
        if (!array_key_exists('password', $payload)) {
            return;
        }
        $userPassword = trim((string) $payload['password']);
        if ($userPassword === '') {
            return;
        }
        $current = $this->linkedUsers->revealOwnerPassword($id);
        if ($current === $userPassword) {
            return;
        }
        if (strlen($userPassword) < 10) {
            return;
        }
        $this->linkedUsers->setOwnerPassword($id, $userPassword);
    }

    public function syncDisplayName(string $extensionId, string $displayName): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $displayName === '') {
            return;
        }
        $row = $this->factory->tenant('extensions_extensions', $ctx)->find($extensionId);
        if ($row === null || (string) $row['display_name'] === $displayName) {
            return;
        }
        $this->factory->tenant('extensions_extensions', $ctx)->update($extensionId, [
            'display_name' => $displayName,
        ]);
    }

    public function deleteInCurrentTenant(string $extensionId): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $records = $this->factory->tenant('extensions_extensions', $ctx);
        if ($records->find($extensionId) === null) {
            return;
        }
        $this->devices->deleteForExtension($extensionId);
        $this->linkedUsers->unlinkExtension($extensionId);
        $this->voicemail->removeForExtension($extensionId);
        $records->delete($extensionId);
        $this->applyState->markPending();
    }

    /**
     * @return array<string, mixed>
     */
    public function rotateSipSecret(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $this->requireExtension($id);
        $out = $this->devices->rotatePrimarySecret($id);
        $this->applyState->markPending();

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function setSipSecret(string $id, array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $this->requireExtension($id);
        $plain = isset($payload['sip_secret']) && is_string($payload['sip_secret'])
            ? $payload['sip_secret']
            : '';
        $out = $this->devices->setPrimarySecret($id, $plain);
        $this->applyState->markPending();

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function revealSipSecret(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $ext = $this->requireExtension($id);
        $device = $this->devices->revealPrimarySecret($id);

        return [
            'id' => $ext['id'],
            'number' => $ext['number'],
            'endpoint' => $device['endpoint'] ?? null,
            'sip_secret' => $device['sip_secret'] ?? null,
            'sip_secret_unreadable' => !empty($device['sip_secret_unreadable']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function revealWebPassword(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $ext = $this->requireExtension($id);

        return [
            'id' => $ext['id'],
            'number' => $ext['number'],
            'web_password' => $this->linkedUsers->revealOwnerPassword($id),
        ];
    }

    public function delete(string $id, bool $touchApply = true): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $this->requireExtension($id);
        $this->devices->deleteForExtension($id);
        $this->linkedUsers->deleteOwnerForExtension($id);
        $this->voicemail->removeForExtension($id);
        $this->factory->tenant('extensions_extensions', $this->current->requireTenant())->delete($id);
        if ($touchApply) {
            $this->applyState->markPending();
        }
    }

    /**
     * @param list<mixed> $ids
     * @return array{deleted: int}
     */
    public function bulkDelete(array $ids): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.write');
        $ctx = $this->current->requireTenant();
        $clean = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !Ulid::isValid($id)) {
                continue;
            }
            $clean[$id] = true;
        }
        $clean = array_keys($clean);
        if (count($clean) > 100) {
            throw new ValidationException(['ids' => ['max']]);
        }
        $deleted = $this->tx->run(function () use ($ctx, $clean): int {
            $n = 0;
            $records = $this->factory->tenant('extensions_extensions', $ctx);
            foreach ($clean as $id) {
                if ($records->find($id) === null) {
                    continue;
                }
                $this->devices->deleteForExtension($id);
                $this->linkedUsers->deleteOwnerForExtension($id);
                $records->delete($id);
                $n++;
            }

            return $n;
        });
        if ($deleted > 0) {
            $this->applyState->markPending();
        }

        return ['deleted' => $deleted];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function registrations(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'extensions.read');
        $this->devices->syncRegistrations();

        return $this->list();
    }

    public function findInCurrentTenant(string $extensionId): ?array
    {
        if ($extensionId === '') {
            return null;
        }
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return null;
        }
        $row = $this->factory->tenant('extensions_extensions', $ctx)->find($extensionId);
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'number' => (string) $row['number'],
            'display_name' => (string) $row['display_name'],
        ];
    }

    public function idByNumber(string $tenantId, string $number): ?string
    {
        $number = trim($number);
        if ($tenantId === '' || $number === '') {
            return null;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number]);
        if ($rows === []) {
            return null;
        }

        return (string) $rows[0]['id'];
    }

    public function numbersByTeam(string $tenantId): array
    {
        $out = [];
        foreach ($this->enabledExtensions($tenantId) as $ext) {
            $teamId = trim((string) ($ext['team_id'] ?? ''));
            if ($teamId === '') {
                continue;
            }
            $out[$teamId][] = (string) $ext['number'];
        }

        return $out;
    }

    public function numbers(string $tenantId): array
    {
        $out = [];
        foreach ($this->enabledExtensions($tenantId) as $ext) {
            $out[] = (string) $ext['number'];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function enabledExtensions(string $tenantId): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            return [];
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rows = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
            $status = strtolower(trim((string) ($ext['status'] ?? 'active')));
            if ($status !== '' && $status !== 'active') {
                continue;
            }
            $number = trim((string) ($ext['number'] ?? ''));
            if ($number === '') {
                continue;
            }
            $rows[] = $ext;
        }

        return $rows;
    }

    public function compileHints(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                $out[] = [
                    'id' => (string) $ext['id'],
                    'tenant_id' => (string) $tenant['id'],
                    'tenant_slug' => (string) $tenant['slug'],
                    'number' => (string) $ext['number'],
                    'display_name' => (string) $ext['display_name'],
                    'ring_timeout' => max(5, (int) ($ext['ring_timeout'] ?? 30)),
                    'outbound_cid' => trim((string) ($ext['outbound_cid'] ?? '')),
                    'call_group' => trim((string) ($ext['call_group'] ?? '')),
                    'pickup_group' => trim((string) ($ext['pickup_group'] ?? '')),
                    'team_id' => trim((string) ($ext['team_id'] ?? '')),
                ];
            }
        }

        return $out;
    }

    public function dialableExtensions(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                $status = strtolower(trim((string) ($ext['status'] ?? 'active')));
                if ($status !== '' && $status !== 'active') {
                    continue;
                }
                $out[] = [
                    'tenant_id' => (string) $tenant['id'],
                    'tenant_slug' => (string) $tenant['slug'],
                    'number' => (string) $ext['number'],
                    'ring_timeout' => max(5, (int) ($ext['ring_timeout'] ?? 30)),
                    'status' => 'active',
                    'fwd_always' => trim((string) ($ext['fwd_always'] ?? '')),
                    'fwd_busy' => trim((string) ($ext['fwd_busy'] ?? '')),
                    'fwd_noanswer' => trim((string) ($ext['fwd_noanswer'] ?? '')),
                    'fwd_unavailable' => trim((string) ($ext['fwd_unavailable'] ?? '')),
                    'dnd' => (int) ($ext['dnd'] ?? 0) === 1,
                    'call_waiting' => (int) ($ext['call_waiting'] ?? 1) === 1,
                    'fmfm_enabled' => (int) ($ext['fmfm_enabled'] ?? 0) === 1,
                    'fmfm_strategy' => $this->normalizeFmfmStrategy($ext['fmfm_strategy'] ?? 'hunt'),
                    'fmfm_list' => trim((string) ($ext['fmfm_list'] ?? '')),
                    'device_ring_mode' => $this->normalizeRingMode($ext['device_ring_mode'] ?? 'together'),
                    'device_ring_order' => $this->normalizeRingOrderCsv($ext['device_ring_order'] ?? ''),
                    'device_ring_delay' => $this->normalizeRingDelay($ext['device_ring_delay'] ?? 5),
                    'record_inbound' => $this->normalizeRecordMode($ext['record_inbound'] ?? 'no'),
                    'record_outbound' => $this->normalizeRecordMode($ext['record_outbound'] ?? 'no'),
                    'team_id' => trim((string) ($ext['team_id'] ?? '')),
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireExtension(string $id): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('extensions_extensions', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Extension not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function listRow(array $row): array
    {
        $always = trim((string) ($row['fwd_always'] ?? ''));
        $busy = trim((string) ($row['fwd_busy'] ?? ''));
        $noanswer = trim((string) ($row['fwd_noanswer'] ?? ''));
        $unavailable = trim((string) ($row['fwd_unavailable'] ?? ''));

        return [
            'id' => $row['id'],
            'number' => $row['number'],
            'display_name' => $row['display_name'],
            'email' => $row['email'] ?? '',
            'department' => $row['department'] ?? '',
            'team_id' => $row['team_id'] ?? '',
            'mobile' => $row['mobile'] ?? '',
            'vm_enabled' => (int) ($row['vm_enabled'] ?? 0) === 1,
            'dnd' => (int) ($row['dnd'] ?? 0) === 1,
            'call_waiting' => (int) ($row['call_waiting'] ?? 1) === 1,
            'cf_enabled' => $always !== '' || $busy !== '' || $noanswer !== '' || $unavailable !== '',
            'fwd_always' => $always,
            'fwd_busy' => $busy,
            'fwd_noanswer' => $noanswer,
            'fwd_unavailable' => $unavailable,
            'fmfm_enabled' => (int) ($row['fmfm_enabled'] ?? 0) === 1,
            'fmfm_strategy' => $this->normalizeFmfmStrategy($row['fmfm_strategy'] ?? 'hunt'),
            'fmfm_list' => trim((string) ($row['fmfm_list'] ?? '')),
        ];
    }

    /**
     * @param \CaptainPbx\CaptainCore\Database\Repository\Records $records
     */
    private function nextFreeNumber($records): string
    {
        $taken = [];
        foreach ($records->pluck('number') as $number) {
            $taken[(int) $number] = true;
        }
        $start = 1001;
        while (isset($taken[$start]) && $start < 99999999) {
            $start++;
        }

        return (string) $start;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $devices = $this->devices->forExtension((string) $row['id']);
        $registered = false;
        foreach ($devices as $device) {
            if (!empty($device['registered'])) {
                $registered = true;
                break;
            }
        }
        $primary = $devices[0] ?? null;

        return [
            'id' => $row['id'],
            'number' => $row['number'],
            'display_name' => $row['display_name'],
            'status' => $row['status'],
            'email' => $row['email'] ?? '',
            'outbound_cid' => $row['outbound_cid'] ?? '',
            'emergency_cid' => $row['emergency_cid'] ?? '',
            'language' => $row['language'] ?? 'en',
            'timezone' => $row['timezone'] ?? '',
            'mobile' => $row['mobile'] ?? '',
            'department' => $row['department'] ?? '',
            'team_id' => $row['team_id'] ?? '',
            'calling_policy_id' => $this->outsidePolicyId($row),
            'calling_outside_policy_id' => $this->outsidePolicyId($row),
            'calling_internal_policy_id' => trim((string) ($row['calling_internal_policy_id'] ?? '')),
            'calling_summary' => $this->callingSummaryLabel($row),
            'ring_timeout' => (int) ($row['ring_timeout'] ?? 30),
            'call_waiting' => (int) ($row['call_waiting'] ?? 1) === 1,
            'dnd' => (int) ($row['dnd'] ?? 0) === 1,
            'vm_enabled' => (int) ($row['vm_enabled'] ?? 0) === 1,
            'vm_pin' => $row['vm_pin'] ?? '',
            'vm_email_mode' => $this->resolveEmailMode($row),
            'vm_attach_format' => $this->resolveAttachFormat($row),
            'fwd_always' => $row['fwd_always'] ?? '',
            'fwd_busy' => $row['fwd_busy'] ?? '',
            'fwd_noanswer' => $row['fwd_noanswer'] ?? '',
            'fwd_unavailable' => $row['fwd_unavailable'] ?? '',
            'fmfm_enabled' => (int) ($row['fmfm_enabled'] ?? 0) === 1,
            'fmfm_strategy' => $this->normalizeFmfmStrategy($row['fmfm_strategy'] ?? 'hunt'),
            'fmfm_list' => trim((string) ($row['fmfm_list'] ?? '')),
            'device_ring_mode' => $this->normalizeRingMode($row['device_ring_mode'] ?? 'together'),
            'device_ring_order' => $this->ringOrderList($row['device_ring_order'] ?? ''),
            'device_ring_delay' => $this->normalizeRingDelay($row['device_ring_delay'] ?? 5),
            'record_inbound' => $row['record_inbound'] ?? 'no',
            'record_outbound' => $row['record_outbound'] ?? 'no',
            'call_group' => $row['call_group'] ?? '',
            'pickup_group' => $row['pickup_group'] ?? '',
            'account_code' => $row['account_code'] ?? '',
            'notes' => $row['notes'] ?? '',
            'device_count' => count($devices),
            'virtual' => $devices === [],
            'registered' => $registered,
            'sip_secret' => null,
            'web_password' => null,
            'endpoint' => $primary['endpoint'] ?? null,
            'sip_username' => isset($primary['endpoint']) && is_string($primary['endpoint']) && $primary['endpoint'] !== ''
                ? EndpointName::authUserFromEndpoint($primary['endpoint'])
                : null,
            'sip_domain' => $this->tenants->sipDomain($this->current->requireTenant()->tenantId()),
            'device' => $primary,
            'user' => $this->linkedUsers->ownerForExtension((string) $row['id']),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @return array{department: string, team_id: string|null}|array{}
     */
    private function assignTeam(array $payload, ?string $ownerUserId, array $existing = []): array
    {
        $creating = $existing === [];
        if (!$creating && !array_key_exists('team_id', $payload) && !array_key_exists('department', $payload)) {
            return [];
        }
        $team = $this->teams->resolveAndAssign(
            isset($payload['team_id']) ? (string) $payload['team_id'] : (isset($existing['team_id']) ? (string) $existing['team_id'] : null),
            isset($payload['department']) ? (string) $payload['department'] : (isset($existing['department']) ? (string) $existing['department'] : null),
            $ownerUserId,
        );

        return [
            'department' => $team['name'],
            'team_id' => $team['id'] !== '' ? $team['id'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function profileFromPayload(array $payload, array $existing): array
    {
        $recordIn = strtolower(trim((string) ($payload['record_inbound'] ?? $existing['record_inbound'] ?? 'no')));
        $recordOut = strtolower(trim((string) ($payload['record_outbound'] ?? $existing['record_outbound'] ?? 'no')));
        if (!in_array($recordIn, self::RECORD_MODES, true)) {
            $recordIn = 'no';
        }
        if (!in_array($recordOut, self::RECORD_MODES, true)) {
            $recordOut = 'no';
        }

        return [
            'email' => $this->optionalString($payload, $existing, 'email'),
            'outbound_cid' => $this->optionalString($payload, $existing, 'outbound_cid'),
            'emergency_cid' => $this->optionalString($payload, $existing, 'emergency_cid'),
            'calling_outside_policy_id' => $this->policySlot(
                $payload,
                $existing,
                'calling_outside_policy_id',
                'calling_policy_id',
            ),
            'calling_internal_policy_id' => $this->policySlot(
                $payload,
                $existing,
                'calling_internal_policy_id',
                null,
            ),
            'calling_policy_id' => $this->policySlot(
                $payload,
                $existing,
                'calling_outside_policy_id',
                'calling_policy_id',
            ),
            'language' => $this->optionalString($payload, $existing, 'language') ?: 'en',
            'timezone' => $this->optionalString($payload, $existing, 'timezone'),
            'mobile' => $this->optionalString($payload, $existing, 'mobile'),
            'department' => $this->optionalString($payload, $existing, 'department'),
            'ring_timeout' => max(5, min(120, (int) ($payload['ring_timeout'] ?? $existing['ring_timeout'] ?? 30))),
            'call_waiting' => $this->boolVal($payload['call_waiting'] ?? $existing['call_waiting'] ?? true) ? 1 : 0,
            'dnd' => $this->boolVal($payload['dnd'] ?? $existing['dnd'] ?? false) ? 1 : 0,
            'vm_enabled' => $this->boolVal($payload['vm_enabled'] ?? $existing['vm_enabled'] ?? false) ? 1 : 0,
            'vm_pin' => $this->resolvePin($payload, $existing),
            'vm_email_mode' => $this->normalizeEmailMode(
                $payload['vm_email_mode'] ?? $this->resolveEmailMode($existing),
            ),
            'vm_attach_format' => $this->normalizeAttachFormat(
                $payload['vm_attach_format'] ?? $this->resolveAttachFormat($existing),
            ),
            // Legacy mirrors kept in sync for older rows / ISO images.
            'vm_email' => $this->optionalString($payload, $existing, 'email'),
            'vm_attach' => $this->normalizeEmailMode(
                $payload['vm_email_mode'] ?? $this->resolveEmailMode($existing),
            ) === 'attach' ? 1 : 0,
            'fwd_always' => $this->optionalString($payload, $existing, 'fwd_always'),
            'fwd_busy' => $this->optionalString($payload, $existing, 'fwd_busy'),
            'fwd_noanswer' => $this->optionalString($payload, $existing, 'fwd_noanswer'),
            'fwd_unavailable' => $this->optionalString($payload, $existing, 'fwd_unavailable'),
            'fmfm_enabled' => $this->boolVal($payload['fmfm_enabled'] ?? $existing['fmfm_enabled'] ?? false) ? 1 : 0,
            'fmfm_strategy' => $this->normalizeFmfmStrategy(
                $payload['fmfm_strategy'] ?? $existing['fmfm_strategy'] ?? 'hunt',
            ),
            'fmfm_list' => $this->normalizeFmfmList(
                $this->optionalString($payload, $existing, 'fmfm_list'),
                (string) ($payload['number'] ?? $existing['number'] ?? ''),
            ),
            'device_ring_mode' => $this->normalizeRingMode(
                $payload['device_ring_mode'] ?? $existing['device_ring_mode'] ?? 'together',
            ),
            'device_ring_order' => $this->normalizeRingOrderCsv(
                $payload['device_ring_order'] ?? $existing['device_ring_order'] ?? '',
            ),
            'device_ring_delay' => $this->normalizeRingDelay(
                $payload['device_ring_delay'] ?? $existing['device_ring_delay'] ?? 5,
            ),
            'record_inbound' => $recordIn,
            'record_outbound' => $recordOut,
            'call_group' => $this->optionalString($payload, $existing, 'call_group'),
            'pickup_group' => $this->optionalString($payload, $existing, 'pickup_group'),
            'account_code' => $this->optionalString($payload, $existing, 'account_code'),
            'notes' => $this->optionalString($payload, $existing, 'notes'),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     */
    private function optionalString(array $payload, array $existing, string $key): string
    {
        if (array_key_exists($key, $payload)) {
            return trim((string) $payload[$key]);
        }

        return trim((string) ($existing[$key] ?? ''));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     */
    private function resolvePin(array $payload, array $existing): string
    {
        $pin = $this->optionalString($payload, $existing, 'vm_pin');
        $number = (string) ($payload['number'] ?? $existing['number'] ?? '');

        return $this->expandPinTemplate($pin, $number);
    }

    /**
     * Tokens: {number}/{ext}, {reverse}, {last2}/{last3}/{last4}, {rand4}/{rand6}.
     * Empty template is left empty (bulk defaults to {number} before create).
     */
    private function expandPinTemplate(string $template, string $number): string
    {
        $template = trim($template);
        if ($template === '' || $number === '' || !str_contains($template, '{')) {
            return $template;
        }
        $last = static function (int $n) use ($number): string {
            return substr(str_pad($number, $n, '0', STR_PAD_LEFT), -$n);
        };

        return strtr($template, [
            '{number}' => $number,
            '{ext}' => $number,
            '{reverse}' => strrev($number),
            '{last2}' => $last(2),
            '{last3}' => $last(3),
            '{last4}' => $last(4),
            '{rand4}' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
            '{rand6}' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        ]);
    }

    private function boolVal(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function normalizeFmfmStrategy(mixed $value): string
    {
        $raw = strtolower(trim((string) $value));

        return $raw === 'ringall' ? 'ringall' : 'hunt';
    }

    private function normalizeFmfmList(string $raw, string $selfNumber): string
    {
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '' || $part === $selfNumber || !preg_match('/^[0-9]{3,8}$/', $part)) {
                continue;
            }
            if (!in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return implode(',', $out);
    }

    private function normalizeRingMode(mixed $value): string
    {
        return strtolower(trim((string) $value)) === 'ordered' ? 'ordered' : 'together';
    }

    private function normalizeRecordMode(mixed $value): string
    {
        $mode = strtolower(trim((string) $value));

        return in_array($mode, self::RECORD_MODES, true) ? $mode : 'no';
    }

    private function normalizeRingDelay(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 5;
        }

        return max(2, min(15, (int) $value));
    }

    /**
     * @return list<string>
     */
    private function ringOrderList(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            $raw = $value;
        } else {
            $raw = preg_split('/[\s,;]+/', trim((string) $value)) ?: [];
        }
        $out = [];
        foreach ($raw as $item) {
            $id = trim((string) $item);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function normalizeRingOrderCsv(mixed $value): string
    {
        return implode(',', $this->ringOrderList($value));
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $payload
     */
    private function syncVoicemail(string $extensionId, array $fields, array $payload, bool $touchApply = true): void
    {
        $mode = $this->normalizeEmailMode($fields['vm_email_mode'] ?? 'off');
        $userEmail = trim((string) ($fields['email'] ?? $payload['email'] ?? ''));
        $this->voicemail->syncFromExtension($extensionId, [
            'enabled' => !empty($fields['vm_enabled']),
            'pin' => (string) ($fields['vm_pin'] ?? ''),
            'email' => $userEmail,
            'email_mode' => $mode,
            'attach_format' => $this->normalizeAttachFormat($fields['vm_attach_format'] ?? 'wav'),
            'display_name' => (string) ($payload['display_name'] ?? ''),
            'touch_apply' => $touchApply,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveEmailMode(array $row): string
    {
        $raw = strtolower(trim((string) ($row['vm_email_mode'] ?? '')));
        if (in_array($raw, ['off', 'notify', 'attach'], true)) {
            return $raw;
        }
        $email = trim((string) ($row['vm_email'] ?? $row['email'] ?? ''));
        if ($email === '') {
            return 'off';
        }

        return !empty($row['vm_attach']) ? 'attach' : 'notify';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveAttachFormat(array $row): string
    {
        return $this->normalizeAttachFormat($row['vm_attach_format'] ?? 'wav');
    }

    private function normalizeEmailMode(mixed $value): string
    {
        $mode = strtolower(trim((string) $value));
        if ($mode === 'link') {
            return 'notify';
        }

        return in_array($mode, ['off', 'notify', 'attach'], true) ? $mode : 'off';
    }

    private function normalizeAttachFormat(mixed $value): string
    {
        return strtolower(trim((string) $value)) === 'mp3' ? 'mp3' : 'wav';
    }

    /** @param array<string, mixed> $row */
    private function outsidePolicyId(array $row): string
    {
        $outside = trim((string) ($row['calling_outside_policy_id'] ?? ''));
        if ($outside !== '') {
            return $outside;
        }

        return trim((string) ($row['calling_policy_id'] ?? ''));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     */
    private function policySlot(array $payload, array $existing, string $primary, ?string $legacy): ?string
    {
        if (array_key_exists($primary, $payload)) {
            $v = trim((string) $payload[$primary]);

            return $v !== '' ? $v : null;
        }
        if ($legacy !== null && array_key_exists($legacy, $payload)) {
            $v = trim((string) $payload[$legacy]);

            return $v !== '' ? $v : null;
        }
        if ($primary === 'calling_outside_policy_id') {
            $v = $this->outsidePolicyId($existing);

            return $v !== '' ? $v : null;
        }
        $v = trim((string) ($existing[$primary] ?? ''));

        return $v !== '' ? $v : null;
    }

    /** @param array<string, mixed> $row */
    private function callingSummaryLabel(array $row): string
    {
        $out = $this->outsidePolicyId($row);
        $inn = trim((string) ($row['calling_internal_policy_id'] ?? ''));
        if ($out === '' && $inn === '') {
            return 'Inside anyone · Outside unrestricted';
        }
        $parts = [];
        $parts[] = $inn !== '' ? 'Inside set' : 'Inside anyone';
        $parts[] = $out !== '' ? 'Outside set' : 'Outside unrestricted';

        return implode(' · ', $parts);
    }

    private function assertExtensionCapacity(TenantContext $ctx): void
    {
        $license = $this->tenants->license($ctx->tenantId());
        $used = $this->factory->tenant('extensions_extensions', $ctx)->count();
        if ($used >= $license['max_extensions']) {
            throw new ConflictException(sprintf(
                'This tenant has no extension seats left (limit %d). Raise the limit under Tenants.',
                $license['max_extensions'],
            ));
        }
    }
}
