<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Telephony\SipIdentityRemap;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Devices\Repository\DeviceStore;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;

final class DeviceService implements SipIdentityRemap
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly DeviceStore $store,
        private readonly SecretBox $secrets,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly ApplyState $applyState,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.read');
        $this->store->syncRegistrations();
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id, bool $revealSecret = false): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.read');

        return $this->publicRow($this->requireDevice($id), $revealSecret);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.write');
        $ctx = $this->current->requireTenant();
        $this->assertDeviceCapacity($ctx);
        $extensionId = trim((string) ($payload['extension_id'] ?? ''));
        $type = trim((string) ($payload['type'] ?? 'desk_phone'));
        $label = trim((string) ($payload['label'] ?? $type));
        $this->validator->assert([
            'extension_id' => $extensionId,
            'type' => $type,
            'label' => $label,
        ], [
            'extension_id' => ['required', 'string'],
            'type' => ['required', 'string'],
            'label' => ['required', 'string'],
        ]);
        if (!in_array($type, ['desk_phone', 'softphone', 'webrtc', 'mobile', 'ata', 'conference'], true)) {
            throw new ValidationException(['type' => ['invalid']]);
        }
        $extension = $this->extensions->findInCurrentTenant($extensionId);
        if ($extension === null) {
            throw new ValidationException(['extension_id' => ['unknown']]);
        }
        $sipDomain = $this->requireCurrentSipDomain();
        $seq = count($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId])) + 1;
        $authUser = EndpointName::authUsername((string) $extension['number'], $seq);
        $endpoint = EndpointName::registerId($authUser, $sipDomain);
        $plain = isset($payload['secret']) && is_string($payload['secret']) && $payload['secret'] !== ''
            ? $payload['secret']
            : bin2hex(random_bytes(8));
        $id = $this->factory->tenant('devices_devices', $ctx)->insert([
            'extension_id' => $extensionId,
            'type' => $type,
            'label' => $label,
            'endpoint_id' => $endpoint,
            'secret_enc' => $this->secrets->encrypt($plain),
            'transport' => trim((string) ($payload['transport'] ?? 'udp')) ?: 'udp',
            'dtmf_mode' => trim((string) ($payload['dtmf_mode'] ?? 'rfc4733')) ?: 'rfc4733',
            'codecs' => trim((string) ($payload['codecs'] ?? 'ulaw,alaw,g722')) ?: 'ulaw,alaw,g722',
            'max_contacts' => max(1, min(8, (int) ($payload['max_contacts'] ?? 1))),
            'qualify_frequency' => max(0, min(3600, (int) ($payload['qualify_frequency'] ?? 60))),
            'force_rport' => !array_key_exists('force_rport', $payload) || !empty($payload['force_rport']) ? 1 : 0,
            'rewrite_contact' => $type === 'webrtc'
                ? 1
                : (!array_key_exists('rewrite_contact', $payload) || !empty($payload['rewrite_contact']) ? 1 : 0),
            'rtp_symmetric' => !array_key_exists('rtp_symmetric', $payload) || !empty($payload['rtp_symmetric']) ? 1 : 0,
            'direct_media' => $type === 'webrtc' ? 0 : (!empty($payload['direct_media']) ? 1 : 0),
            'apply_state' => 'pending',
            'registered' => 0,
            'registered_at' => null,
            'enabled' => 1,
        ]);
        if ($touchApply) {
            $this->applyState->markPending();
        }
        $this->log->info('Devices', 'device.create', 'Provisioned device ' . $endpoint);
        $out = $this->get($id, true);
        $out['sip_secret'] = $plain;

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.write');
        $this->requireDevice($id);
        $ctx = $this->current->requireTenant();
        $patch = [];
        foreach (['label', 'transport', 'dtmf_mode', 'codecs'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field]) && $payload[$field] !== '') {
                $patch[$field] = $payload[$field];
            }
        }
        if (array_key_exists('max_contacts', $payload)) {
            $patch['max_contacts'] = max(1, min(8, (int) $payload['max_contacts']));
        }
        if (array_key_exists('qualify_frequency', $payload)) {
            $patch['qualify_frequency'] = max(0, min(3600, (int) $payload['qualify_frequency']));
        }
        foreach (['force_rport', 'rewrite_contact', 'rtp_symmetric', 'direct_media'] as $flag) {
            if (array_key_exists($flag, $payload)) {
                $patch[$flag] = !empty($payload[$flag]) ? 1 : 0;
            }
        }
        $row = $this->factory->tenant('devices_devices', $ctx)->find($id) ?? [];
        $nextType = (string) ($payload['type'] ?? $row['type'] ?? 'desk_phone');
        if (isset($payload['type']) && is_string($payload['type']) && $payload['type'] !== '') {
            $patch['type'] = $payload['type'];
        }
        if ($nextType === 'webrtc') {
            $patch['direct_media'] = 0;
            $patch['rewrite_contact'] = 1;
        }
        if ($patch !== []) {
            $patch['apply_state'] = 'pending';
            $this->factory->tenant('devices_devices', $ctx)->update($id, $patch);
            if ($touchApply) {
                $this->applyState->markPending();
            }
        }

        return $this->get($id, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rotateSecret(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.secret.rotate');
        $this->requireDevice($id);
        $ctx = $this->current->requireTenant();
        $plain = bin2hex(random_bytes(8));
        $this->factory->tenant('devices_devices', $ctx)->update($id, [
            'secret_enc' => $this->secrets->encrypt($plain),
            'apply_state' => 'pending',
        ]);
        $this->applyState->markPending();
        $out = $this->get($id, true);
        $out['sip_secret'] = $plain;

        return $out;
    }

    public function delete(string $id, bool $touchApply = true): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'devices.write');
        $this->requireDevice($id);
        $this->factory->tenant('devices_devices', $this->current->requireTenant())->delete($id);
        if ($touchApply) {
            $this->applyState->markPending();
        }
    }

    public function forExtension(string $extensionId): array
    {
        return $this->store->forExtension($extensionId);
    }

    public function deleteForExtension(string $extensionId): void
    {
        $this->store->deleteForExtension($extensionId);
    }

    public function syncRegistrations(): void
    {
        $this->store->syncRegistrations();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function compileRows(): array
    {
        $byExt = [];
        foreach ($this->extensions->compileHints() as $hint) {
            $byExt[$hint['id']] = $hint;
        }
        $out = [];
        $unreadable = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $sipDomain = strtolower(trim((string) ($tenant['sip_domain'] ?? '')));
            if ($sipDomain === '') {
                continue;
            }
            $rowsByExt = [];
            foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
                if ((int) ($row['enabled'] ?? 1) !== 1) {
                    continue;
                }
                $extId = (string) $row['extension_id'];
                $rowsByExt[$extId][] = $row;
            }
            foreach ($rowsByExt as $extId => $rows) {
                usort($rows, static function (array $a, array $b): int {
                    return strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''))
                        ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
                });
                $hint = $byExt[$extId] ?? null;
                if ($hint === null) {
                    continue;
                }
                $number = (string) $hint['number'];
                foreach ($rows as $i => $row) {
                    $seq = $i + 1;
                    $authUser = EndpointName::authUsername($number, $seq);
                    $endpoint = EndpointName::registerId($authUser, $sipDomain);
                    if ((string) ($row['endpoint_id'] ?? '') !== $endpoint) {
                        $this->factory->tenant('devices_devices', $ctx)->update((string) $row['id'], [
                            'endpoint_id' => $endpoint,
                            'apply_state' => 'pending',
                        ]);
                        $this->applyState->markPending();
                        $row['endpoint_id'] = $endpoint;
                    }
                    $enc = (string) ($row['secret_enc'] ?? '');
                    if ($enc === '') {
                        $unreadable[] = $number;
                        continue;
                    }
                    try {
                        $secret = $this->secrets->decrypt($enc);
                    } catch (\Throwable) {
                        $unreadable[] = $number;
                        continue;
                    }
                    $out[] = [
                        'tenant_id' => $tenant['id'],
                        'tenant_slug' => $tenant['slug'],
                        'sip_domain' => $sipDomain,
                        'extension_id' => $row['extension_id'],
                        'id' => (string) $row['id'],
                        'number' => $number,
                        'display_name' => $hint['display_name'],
                        'outbound_cid' => (string) ($hint['outbound_cid'] ?? ''),
                        'ring_timeout' => (int) ($hint['ring_timeout'] ?? 30),
                        'call_group' => (string) ($hint['call_group'] ?? ''),
                        'pickup_group' => (string) ($hint['pickup_group'] ?? ''),
                        'team_id' => (string) ($hint['team_id'] ?? ''),
                        'endpoint' => $endpoint,
                        'type' => (string) ($row['type'] ?? 'desk_phone'),
                        'auth_username' => $authUser,
                        'secret' => $secret,
                        'transport' => $row['transport'],
                        'dtmf_mode' => (string) ($row['dtmf_mode'] ?? 'rfc4733'),
                        'codecs' => (string) ($row['codecs'] ?? 'ulaw,alaw,g722'),
                        'max_contacts' => max(1, (int) ($row['max_contacts'] ?? 1)),
                        'qualify_frequency' => max(0, (int) ($row['qualify_frequency'] ?? 60)),
                        'force_rport' => (int) ($row['force_rport'] ?? 1) === 1,
                        'rewrite_contact' => (int) ($row['rewrite_contact'] ?? 1) === 1,
                        'rtp_symmetric' => (int) ($row['rtp_symmetric'] ?? 1) === 1,
                        'direct_media' => (int) ($row['direct_media'] ?? 0) === 1,
                        'context' => EndpointName::fromInternal((string) $tenant['slug']),
                    ];
                }
            }
        }
        if ($unreadable !== []) {
            $list = implode(', ', array_values(array_unique($unreadable)));
            throw new \RuntimeException(
                'Cannot decrypt SIP secrets for extensions: ' . $list
                . '. Open each one, generate a new SIP password, then Sync & Apply again.',
            );
        }

        return $out;
    }

    public function remapTenantSipDomain(string $tenantId, string $oldSipDomain, string $newSipDomain): void
    {
        $new = strtolower(trim($newSipDomain));
        if ($tenantId === '' || $new === '') {
            return;
        }
        $numbers = [];
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) ($hint['tenant_id'] ?? '') !== $tenantId) {
                continue;
            }
            $num = (string) ($hint['number'] ?? '');
            if ($num === '') {
                continue;
            }
            $numbers[(string) $hint['id']] = $num;
        }
        $this->store->remapSipDomain($tenantId, $new, $numbers);
        $this->log->info('Devices', 'sip.domain.remap', 'SIP identities remapped after tenant domain change', [
            'tenant_id' => $tenantId,
            'old' => strtolower(trim($oldSipDomain)),
            'new' => $new,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireDevice(string $id): array
    {
        $row = $this->factory->tenant('devices_devices', $this->current->requireTenant())->find($id);
        if ($row === null) {
            throw new NotFoundException('Device not found');
        }

        return $row;
    }

    private function requireCurrentTenantSlug(): string
    {
        $slug = $this->tenants->slug($this->current->requireTenant()->tenantId());
        if ($slug === null || $slug === '') {
            throw new NotFoundException('Tenant not found');
        }

        return $slug;
    }

    private function requireCurrentSipDomain(): string
    {
        $domain = $this->tenants->sipDomain($this->current->requireTenant()->tenantId());
        $domain = is_string($domain) ? strtolower(trim($domain)) : '';
        if ($domain === '') {
            throw new ConflictException('Tenant SIP domain is not configured.');
        }

        return $domain;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row, bool $revealSecret = false): array
    {
        $endpoint = (string) ($row['endpoint_id'] ?? '');
        $out = [
            'id' => $row['id'],
            'extension_id' => $row['extension_id'],
            'type' => $row['type'],
            'label' => $row['label'],
            'endpoint' => $endpoint,
            'sip_username' => EndpointName::authUserFromEndpoint($endpoint),
            'transport' => $row['transport'],
            'dtmf_mode' => $row['dtmf_mode'] ?? 'rfc4733',
            'codecs' => $row['codecs'] ?? 'ulaw,alaw,g722',
            'max_contacts' => (int) ($row['max_contacts'] ?? 1),
            'apply_state' => $row['apply_state'],
            'registered' => (int) $row['registered'] === 1,
            'enabled' => (int) ($row['enabled'] ?? 1) === 1,
            'sip_secret' => null,
        ];
        if ($revealSecret) {
            try {
                $out['sip_secret'] = $this->secrets->decrypt((string) $row['secret_enc']);
            } catch (\Throwable) {
                $out['sip_secret'] = null;
                $out['sip_secret_unreadable'] = true;
            }
        }

        return $out;
    }

    private function assertDeviceCapacity(TenantContext $ctx): void
    {
        $license = $this->tenants->license($ctx->tenantId());
        $used = count($this->factory->tenant('devices_devices', $ctx)->all());
        if ($used >= $license['max_devices']) {
            throw new ConflictException(sprintf(
                'This tenant has no device seats left (limit %d). Raise the limit under Tenants, or shorten the range.',
                $license['max_devices'],
            ));
        }
    }
}
