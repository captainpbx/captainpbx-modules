<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Webrtc\Service;

use CaptainPbx\CaptainCore\Asterisk\AsteriskOperations;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\BrowserIceServers;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\SoftphoneBootstrap;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

final class WebrtcService implements SoftphoneBootstrap
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly RecordsFactory $factory,
        private readonly ExtensionLookup $extensions,
        private readonly DeviceDirectory $devices,
        private readonly WebrtcSettingsStore $settings,
        private readonly BrowserIceServers $ice,
        private readonly ApplyState $applyState,
        private readonly AsteriskOperations $asterisk,
        private readonly RequestStack $requests,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'webrtc.read');
        $cfg = $this->settings->get();
        $host = $this->publicHost();
        $ice = $this->ice->forBrowser();

        return [
            'enabled' => $cfg['enabled'],
            'wss_path' => '/asterisk/ws',
            'wss_url' => $host !== '' ? 'wss://' . $host . '/asterisk/ws' : null,
            'https_ready' => $host !== '',
            'hostname' => $host !== '' ? $host : null,
            'stun_urls' => $this->urlsFromIce($ice, 'stun'),
            'turn_configured' => $this->urlsFromIce($ice, 'turn') !== [],
            'apply_pending' => $this->applyState->pending(),
        ];
    }

    /**
     * Lazy-provision WebRTC device for the caller's linked extension and return SIP.js bootstrap.
     *
     * @return array<string, mixed>
     */
    public function session(?string $extensionId = null): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'webrtc.read');
        $cfg = $this->settings->get();
        if (!$cfg['enabled']) {
            throw new ConflictException('Browser phone is disabled on this appliance.');
        }
        $ctx = $this->current->requireTenant();
        $link = $this->resolveExtensionLink((string) $identity->id, $extensionId);
        $ext = $this->extensions->findInCurrentTenant((string) $link['extension_id']);
        if ($ext === null) {
            throw new NotFoundException('Extension not found');
        }
        $ensured = $this->devices->ensureWebrtc(
            (string) $ext['id'],
            (string) $ext['number'],
            true,
            ['qualify_frequency' => (int) $cfg['qualify_frequency']],
        );
        $device = $ensured['device'];
        $secret = (string) ($ensured['sip_secret'] ?? $device['sip_secret'] ?? '');
        if ($secret === '') {
            throw new ConflictException('Unable to reveal browser phone credentials.');
        }

        // First portal open creates 1001-2 (etc.) - Sync & Apply so INVITE auth succeeds
        // without requiring the portal user to have asterisk.config.apply.
        $needsApply = $this->applyState->pending()
            || (string) ($device['apply_state'] ?? '') === 'pending'
            || !empty($ensured['created']);
        if ($needsApply) {
            try {
                $this->asterisk->applyFromCli();
            } catch (Throwable $e) {
                throw new ConflictException(
                    'Browser phone needs Sync & Apply before it can register: ' . $e->getMessage(),
                );
            }
            $device['apply_state'] = 'applied';
            $needsApply = false;
        }

        $sipDomain = trim((string) ($this->tenants->sipDomain($ctx->tenantId()) ?? ''));
        if ($sipDomain === '') {
            throw new ConflictException('Tenant SIP domain is not configured.');
        }

        $host = $this->publicHost();
        if ($host === '') {
            throw new ConflictException('HTTPS hostname is not ready. Open the PBX with a real hostname and deploy a certificate.');
        }

        $endpoint = (string) ($device['endpoint'] ?? '');
        if ($endpoint === '') {
            throw new ConflictException('Browser phone device has no endpoint id.');
        }
        $authUser = EndpointName::authUserFromEndpoint($endpoint);
        if ($authUser === '') {
            throw new ConflictException('Browser phone device has no auth username.');
        }

        return [
            'created' => (bool) ($ensured['created'] ?? false),
            'needs_apply' => $needsApply,
            'wss_url' => 'wss://' . $host . '/asterisk/ws',
            'sip_domain' => $sipDomain,
            'extension' => [
                'id' => $ext['id'],
                'number' => $ext['number'],
                'display_name' => $ext['display_name'],
            ],
            'device' => [
                'id' => $device['id'] ?? null,
                'endpoint' => $endpoint,
                'label' => $device['label'] ?? 'Browser phone',
                'registered' => (bool) ($device['registered'] ?? false),
            ],
            'sip' => [
                'uri' => 'sip:' . $authUser . '@' . $sipDomain,
                'authorization_username' => $authUser,
                'password' => $secret,
                'display_name' => (string) $ext['display_name'],
            ],
            'ice_servers' => $this->ice->forBrowser(),
            ...$this->clientLoadFrom($cfg),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function clientLoad(): array
    {
        return $this->clientLoadFrom($this->settings->get());
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    private function clientLoadFrom(array $cfg): array
    {
        return [
            'keepalive_seconds' => (int) $cfg['keepalive_seconds'],
            'register_expires' => (int) $cfg['register_expires'],
            'startup_jitter_ms' => (int) $cfg['startup_jitter_ms'],
            'reconnect_delay_ms' => (int) $cfg['reconnect_delay_ms'],
            'reconnect_max_ms' => (int) $cfg['reconnect_max_ms'],
            'reconnect_attempts' => (int) $cfg['reconnect_attempts'],
            'parked_poll_ms' => (int) $cfg['parked_poll_ms'],
            'ice_gathering_timeout_ms' => (int) $cfg['ice_gathering_timeout_ms'],
            'events_reconnect_delay_ms' => (int) $cfg['events_reconnect_delay_ms'],
            'events_reconnect_max_ms' => (int) $cfg['events_reconnect_max_ms'],
            'desk_poll_ms' => (int) $cfg['desk_poll_ms'],
            'wallboard_poll_ms' => (int) $cfg['wallboard_poll_ms'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'webrtc.admin');

        return $this->settings->get();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveSettings(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'webrtc.admin');

        return $this->settings->save($payload);
    }

    private function publicHost(): string
    {
        $req = $this->requests->getCurrentRequest();
        if ($req !== null) {
            $h = strtolower(trim($req->getHost()));
            if ($this->usablePublicHost($h)) {
                return $h;
            }
        }
        $networkDesired = $this->paths->systemDesiredFile('network.json');
        if (@is_readable($networkDesired)) {
            $raw = @file_get_contents($networkDesired);
            if (is_string($raw) && $raw !== '') {
                try {
                    $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                    $hint = is_array($decoded) ? strtolower(trim((string) ($decoded['hostname'] ?? ''))) : '';
                    if ($this->usablePublicHost($hint)) {
                        return $hint;
                    }
                } catch (\Throwable) {
                }
            }
        }

        return '';
    }

    private function usablePublicHost(string $host): bool
    {
        return $host !== '';
    }

    /**
     * @param list<array{urls: list<string>|string, username?: string, credential?: string}> $ice
     * @return list<string>
     */
    private function urlsFromIce(array $ice, string $scheme): array
    {
        $out = [];
        foreach ($ice as $entry) {
            $urls = $entry['urls'] ?? [];
            if (is_string($urls)) {
                $urls = [$urls];
            }
            foreach ($urls as $url) {
                $u = strtolower(trim((string) $url));
                if (str_starts_with($u, $scheme . ':') || str_starts_with($u, $scheme . 's:')) {
                    $out[] = (string) $url;
                }
            }
        }

        return $out;
    }

    /**
     * @return array{extension_id: string, relation: string}
     */
    private function resolveExtensionLink(string $userId, ?string $extensionId): array
    {
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $userId]);
        if ($rows === []) {
            throw new ValidationException(['extension' => ['no_extension_linked']]);
        }
        if ($extensionId !== null && $extensionId !== '') {
            foreach ($rows as $row) {
                if ((string) $row['extension_id'] === $extensionId) {
                    return [
                        'extension_id' => (string) $row['extension_id'],
                        'relation' => (string) ($row['relation'] ?? 'owner'),
                    ];
                }
            }
            throw new ValidationException(['extension_id' => ['not_linked']]);
        }
        foreach ($rows as $row) {
            if ((string) ($row['relation'] ?? '') === 'owner') {
                return [
                    'extension_id' => (string) $row['extension_id'],
                    'relation' => 'owner',
                ];
            }
        }

        return [
            'extension_id' => (string) $rows[0]['extension_id'],
            'relation' => (string) ($rows[0]['relation'] ?? 'shared'),
        ];
    }
}
