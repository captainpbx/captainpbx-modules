<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Devices\Repository;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Asterisk\PjsipObjectInventory;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;

/**
 * Device rows without ExtensionLookup - keeps Extensions ↔ Devices acyclic.
 */
final class DeviceStore implements DeviceDirectory
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
        private readonly SecretBox $secrets,
        private readonly ApplyState $applyState,
    ) {
    }

    public function forExtension(string $extensionId): array
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return [];
        }
        $out = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]) as $row) {
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    public function provisionPrimary(string $extensionId, string $number, array $opts = []): array
    {
        $ctx = $this->current->requireTenant();
        $this->assertDeviceCapacity();
        $existing = $this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]);
        if ($existing !== []) {
            return $this->publicRow($existing[0]);
        }
        $slug = $this->tenants->slug($ctx->tenantId());
        if ($slug === null || $slug === '') {
            throw new NotFoundException('Tenant not found');
        }
        $type = trim((string) ($opts['type'] ?? 'desk_phone'));
        if (!in_array($type, ['desk_phone', 'softphone', 'webrtc', 'mobile', 'ata', 'conference'], true)) {
            $type = 'desk_phone';
        }
        $label = trim((string) ($opts['label'] ?? $number . ' phone'));
        $transport = trim((string) ($opts['transport'] ?? 'udp'));
        if (!in_array($transport, ['udp', 'tcp', 'tls', 'ws', 'wss'], true)) {
            $transport = 'udp';
        }
        $codecs = trim((string) ($opts['codecs'] ?? 'ulaw,alaw,g722'));
        $dtmf = trim((string) ($opts['dtmf_mode'] ?? 'rfc4733'));
        $maxContacts = max(1, min(8, (int) ($opts['max_contacts'] ?? 5)));
        $plain = isset($opts['secret']) && is_string($opts['secret']) && $opts['secret'] !== ''
            ? $opts['secret']
            : bin2hex(random_bytes(8));
        $domain = $this->tenants->sipDomain($ctx->tenantId());
        $domain = is_string($domain) ? strtolower(trim($domain)) : '';
        if ($domain === '') {
            throw new ConflictException('Tenant SIP domain is not configured.');
        }
        $endpoint = EndpointName::registerId(EndpointName::authUsername($number, 1), $domain);
        $id = $this->factory->tenant('devices_devices', $ctx)->insert([
            'extension_id' => $extensionId,
            'type' => $type,
            'label' => $label,
            'endpoint_id' => $endpoint,
            'secret_enc' => $this->secrets->encrypt($plain),
            'transport' => $transport,
            'dtmf_mode' => $dtmf,
            'codecs' => $codecs,
            'max_contacts' => $maxContacts,
            'qualify_frequency' => max(0, min(3600, (int) ($opts['qualify_frequency'] ?? 60))),
            'force_rport' => !array_key_exists('force_rport', $opts) || !empty($opts['force_rport']) ? 1 : 0,
            'rewrite_contact' => $type === 'webrtc'
                ? 1
                : (!array_key_exists('rewrite_contact', $opts) || !empty($opts['rewrite_contact']) ? 1 : 0),
            'rtp_symmetric' => !array_key_exists('rtp_symmetric', $opts) || !empty($opts['rtp_symmetric']) ? 1 : 0,
            'direct_media' => $type === 'webrtc' ? 0 : (!empty($opts['direct_media']) ? 1 : 0),
            'apply_state' => 'pending',
            'registered' => 0,
            'registered_at' => null,
            'enabled' => 1,
        ]);
        if (($opts['touch_apply'] ?? true) !== false) {
            $this->applyState->markPending();
        }
        $out = $this->publicRow($this->factory->tenant('devices_devices', $ctx)->find($id) ?? []);
        $out['sip_secret'] = $plain;

        return $out;
    }

    public function updatePrimary(string $extensionId, array $opts): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $rows = $this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]);
        if ($rows === []) {
            return;
        }
        $patch = [];
        if (isset($opts['type']) && is_string($opts['type']) && $opts['type'] !== '') {
            $patch['type'] = $opts['type'];
        }
        if (isset($opts['label']) && is_string($opts['label']) && $opts['label'] !== '') {
            $patch['label'] = $opts['label'];
        }
        if (isset($opts['transport']) && is_string($opts['transport']) && $opts['transport'] !== '') {
            $patch['transport'] = $opts['transport'];
        }
        if (isset($opts['codecs']) && is_string($opts['codecs'])) {
            $patch['codecs'] = $opts['codecs'];
        }
        if (isset($opts['dtmf_mode']) && is_string($opts['dtmf_mode'])) {
            $patch['dtmf_mode'] = $opts['dtmf_mode'];
        }
        if (isset($opts['max_contacts'])) {
            $patch['max_contacts'] = max(1, min(8, (int) $opts['max_contacts']));
        }
        if (isset($opts['qualify_frequency'])) {
            $patch['qualify_frequency'] = max(0, min(3600, (int) $opts['qualify_frequency']));
        }
        foreach (['force_rport', 'rewrite_contact', 'rtp_symmetric', 'direct_media'] as $flag) {
            if (array_key_exists($flag, $opts) && $opts[$flag] !== null) {
                $patch[$flag] = !empty($opts[$flag]) ? 1 : 0;
            }
        }
        $nextType = (string) ($patch['type'] ?? $rows[0]['type'] ?? 'desk_phone');
        if ($nextType === 'webrtc') {
            $patch['direct_media'] = 0;
            $patch['rewrite_contact'] = 1;
        }
        if ($patch === []) {
            return;
        }
        $patch['apply_state'] = 'pending';
        $this->factory->tenant('devices_devices', $ctx)->update((string) $rows[0]['id'], $patch);
        $this->applyState->markPending();
    }

    public function rotatePrimarySecret(string $extensionId): array
    {
        return $this->writePrimarySecret($extensionId, bin2hex(random_bytes(8)));
    }

    public function setPrimarySecret(string $extensionId, string $plain): array
    {
        $plain = trim($plain);
        $current = $this->revealPrimarySecret($extensionId);
        if (($current['sip_secret'] ?? null) === $plain) {
            return $current;
        }
        if (strlen($plain) < 8 || strlen($plain) > 64) {
            throw new ValidationException(['sip_secret' => ['length']]);
        }
        if (!preg_match('/^[\x20-\x7E]+$/', $plain)) {
            throw new ValidationException(['sip_secret' => ['format']]);
        }

        return $this->writePrimarySecret($extensionId, $plain);
    }

    public function revealPrimarySecret(string $extensionId): array
    {
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]);
        if ($rows === []) {
            throw new NotFoundException('Device not found');
        }
        $row = $rows[0];
        $out = $this->publicRow($row);
        $enc = (string) ($row['secret_enc'] ?? '');
        if ($enc === '') {
            $out['sip_secret'] = null;

            return $out;
        }
        try {
            $out['sip_secret'] = $this->secrets->decrypt($enc);
        } catch (\Throwable) {
            // APP_SECRET / pepper mismatch - let the operator rotate instead of failing the whole edit modal.
            $out['sip_secret'] = null;
            $out['sip_secret_unreadable'] = true;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function writePrimarySecret(string $extensionId, string $plain): array
    {
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]);
        if ($rows === []) {
            throw new NotFoundException('Device not found');
        }
        $this->factory->tenant('devices_devices', $ctx)->update((string) $rows[0]['id'], [
            'secret_enc' => $this->secrets->encrypt($plain),
            'apply_state' => 'pending',
        ]);
        $this->applyState->markPending();
        $out = $this->publicRow($rows[0]);
        $out['sip_secret'] = $plain;

        return $out;
    }

    public function deleteForExtension(string $extensionId): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $records = $this->factory->tenant('devices_devices', $ctx);
        $deleted = false;
        foreach ($records->where(['extension_id' => $extensionId]) as $row) {
            $records->delete((string) $row['id']);
            $deleted = true;
        }
        if ($deleted) {
            $this->applyState->markPending();
        }
    }

    public function syncRegistrations(): void
    {
        $live = $this->ami->registrations();
        // Empty map is what SocketAmiClient returns when AMI is unconfigured or login fails.
        // Do not wipe devices_devices.registered in that case (EndpointWatch falls back to DB).
        if ($live === [] && !$this->ami->ping()) {
            return;
        }
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s.u');
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
            $reg = $live[(string) $row['endpoint_id']] ?? false;
            $this->factory->tenant('devices_devices', $ctx)->update((string) $row['id'], [
                'registered' => $reg ? 1 : 0,
                'registered_at' => $reg ? $now : $row['registered_at'],
            ]);
        }
    }

    public function compileDialEndpoints(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
                if ((int) ($row['enabled'] ?? 1) !== 1) {
                    continue;
                }
                $endpoint = trim((string) ($row['endpoint_id'] ?? ''));
                if ($endpoint === '') {
                    continue;
                }
                $out[] = [
                    'tenant_id' => (string) $tenant['id'],
                    'tenant_slug' => (string) $tenant['slug'],
                    'extension_id' => (string) $row['extension_id'],
                    'endpoint' => $endpoint,
                ];
            }
        }

        return $out;
    }

    public function ensureWebrtc(string $extensionId, string $number, bool $revealSecret = false, array $opts = []): array
    {
        $ctx = $this->current->requireTenant();
        $existing = null;
        foreach ($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId]) as $row) {
            if ((string) ($row['type'] ?? '') === 'webrtc') {
                $existing = $row;
                break;
            }
        }
        if ($existing !== null) {
            $device = $this->publicRow($existing);
            $out = ['device' => $device, 'created' => false];
            if ($revealSecret) {
                try {
                    $out['sip_secret'] = $this->secrets->decrypt((string) $existing['secret_enc']);
                } catch (\Throwable) {
                    throw new ConflictException('Unable to reveal browser phone credentials.');
                }
                $out['device']['sip_secret'] = $out['sip_secret'];
            }

            return $out;
        }

        $this->assertDeviceCapacity();
        $domain = $this->tenants->sipDomain($ctx->tenantId());
        $domain = is_string($domain) ? strtolower(trim($domain)) : '';
        if ($domain === '') {
            throw new ConflictException('Tenant SIP domain is not configured.');
        }
        $seq = count($this->factory->tenant('devices_devices', $ctx)->where(['extension_id' => $extensionId])) + 1;
        $authUser = EndpointName::authUsername($number, $seq);
        $endpoint = EndpointName::registerId($authUser, $domain);
        $plain = bin2hex(random_bytes(8));
        $id = $this->factory->tenant('devices_devices', $ctx)->insert([
            'extension_id' => $extensionId,
            'type' => 'webrtc',
            'label' => 'Browser phone',
            'endpoint_id' => $endpoint,
            'secret_enc' => $this->secrets->encrypt($plain),
            'transport' => 'ws',
            'dtmf_mode' => 'rfc4733',
            'codecs' => \CaptainPbx\CaptainCore\Asterisk\AsteriskCodecCapabilities::webrtcDesiredCodecs(),
            'max_contacts' => 2,
            'qualify_frequency' => max(0, min(3600, (int) ($opts['qualify_frequency'] ?? 0))),
            'apply_state' => 'pending',
            'registered' => 0,
            'registered_at' => null,
            'enabled' => 1,
        ]);
        $this->applyState->markPending();
        $row = $this->factory->tenant('devices_devices', $ctx)->find($id);
        $device = $this->publicRow($row ?? []);
        $out = ['device' => $device, 'created' => true, 'sip_secret' => $plain];
        $out['device']['sip_secret'] = $plain;

        return $out;
    }

    /**
     * After sip_domain change: rewrite endpoint_id for every device in the tenant.
     *
     * @param array<string, string> $extensionNumbers map extension_id => number
     */
    public function remapSipDomain(string $tenantId, string $newSipDomain, array $extensionNumbers): void
    {
        $domain = strtolower(trim($newSipDomain));
        if ($domain === '') {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rowsByExt = [];
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
            $rowsByExt[(string) $row['extension_id']][] = $row;
        }
        $changed = false;
        $retired = [];
        foreach ($rowsByExt as $extId => $rows) {
            $number = $extensionNumbers[$extId] ?? null;
            if (!is_string($number) || $number === '') {
                continue;
            }
            usort($rows, static function (array $a, array $b): int {
                return strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''))
                    ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
            });
            foreach ($rows as $i => $row) {
                $endpoint = EndpointName::registerId(EndpointName::authUsername($number, $i + 1), $domain);
                $old = (string) ($row['endpoint_id'] ?? '');
                if ($old === $endpoint) {
                    continue;
                }
                $this->factory->tenant('devices_devices', $ctx)->update((string) $row['id'], [
                    'endpoint_id' => $endpoint,
                    'apply_state' => 'pending',
                    'registered' => 0,
                    'registered_at' => null,
                ]);
                if ($old !== '') {
                    $retired[] = $old;
                }
                $changed = true;
            }
        }
        if ($changed) {
            $this->applyState->markPending();
            $objects = [];
            foreach ($retired as $oldId) {
                foreach (PjsipObjectInventory::retireIdentity($oldId) as $obj) {
                    $objects[] = $obj;
                }
            }
            $this->ami->destroyPjsipObjects($objects);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        if ($row === []) {
            return [];
        }
        $endpoint = (string) ($row['endpoint_id'] ?? '');

        return [
            'id' => $row['id'],
            'extension_id' => $row['extension_id'] ?? '',
            'type' => $row['type'] ?? 'desk_phone',
            'label' => $row['label'] ?? '',
            'endpoint' => $endpoint,
            'sip_username' => EndpointName::authUserFromEndpoint($endpoint),
            'transport' => $row['transport'] ?? 'udp',
            'dtmf_mode' => $row['dtmf_mode'] ?? 'rfc4733',
            'codecs' => $row['codecs'] ?? 'ulaw,alaw,g722',
            'max_contacts' => (int) ($row['max_contacts'] ?? 1),
            'qualify_frequency' => (int) ($row['qualify_frequency'] ?? 60),
            'force_rport' => (int) ($row['force_rport'] ?? 1) === 1,
            'rewrite_contact' => (int) ($row['rewrite_contact'] ?? 1) === 1,
            'rtp_symmetric' => (int) ($row['rtp_symmetric'] ?? 1) === 1,
            'direct_media' => (int) ($row['direct_media'] ?? 0) === 1,
            'apply_state' => $row['apply_state'] ?? 'pending',
            'registered' => (int) ($row['registered'] ?? 0) === 1,
            'enabled' => (int) ($row['enabled'] ?? 1) === 1,
            'sip_secret' => null,
        ];
    }

    private function assertDeviceCapacity(): void
    {
        $ctx = $this->current->requireTenant();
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
