<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Asterisk\AsteriskOperations;
use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\AriClient;
use CaptainPbx\CaptainCore\Asterisk\PjsipObjectInventory;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Asterisk\FeatureStateRehydrate;
use CaptainPbx\CaptainCore\Presence\PresenceRehydrate;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\Asterisk\Repository\SettingsRepository;

final class AsteriskService implements AsteriskOperations
{
    public const AMI_DOWN_DEDUPE = 'asterisk.ami.not_connected';

    /**
     * @param iterable<FeatureStateRehydrate> $featureStateRehydrates
     */
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SecretBox $secrets,
        private readonly AmiClient $ami,
        private readonly AriClient $ari,
        private readonly ConfigurationManager $config,
        private readonly EventManager $events,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Validator $validator,
        private readonly AppLogger $log,
        private readonly ApplyState $applyState,
        private readonly NotificationCenter $notifications,
        private readonly RtpFirewallSync $rtpFirewall,
        private readonly PresenceRehydrate $presenceRehydrate,
        private readonly iterable $featureStateRehydrates = [],
    ) {
    }

    /**
     * First-boot: store the appliance AMI secret (from /etc/captainpbx/ami.secret).
     * Does not rotate an admin-set secret. Never returns the plaintext.
     */
    public function seedPlatformAmiFromFile(string $path): bool
    {
        if (!is_readable($path)) {
            return false;
        }
        $plain = trim((string) file_get_contents($path));
        if (strlen($plain) < 12) {
            return false;
        }
        $existing = $this->settings->current() ?? [];
        if (is_string($existing['ami_secret_enc'] ?? null) && $existing['ami_secret_enc'] !== '') {
            return false;
        }
        $this->settings->save([
            'ami_host' => (string) ($existing['ami_host'] ?? '127.0.0.1'),
            'ami_port' => (int) ($existing['ami_port'] ?? 5038),
            'ami_username' => (string) ($existing['ami_username'] ?? 'captain'),
            'ami_secret_enc' => $this->secrets->encrypt($plain),
            'ami_events' => (int) ($existing['ami_events'] ?? 1),
            'ari_base_url' => (string) ($existing['ari_base_url'] ?? 'http://127.0.0.1:8088'),
            'ari_username' => (string) ($existing['ari_username'] ?? 'captain'),
            'ari_secret_enc' => $existing['ari_secret_enc'] ?? null,
            'ari_app' => (string) ($existing['ari_app'] ?? 'captain'),
            'apply_state' => (string) ($existing['apply_state'] ?? 'pending'),
            'last_error' => $existing['last_error'] ?? null,
        ]);
        $this->log->info('Asterisk', 'ami.seed', 'Platform AMI secret stored');

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.connection.read');

        return $this->publicSettings($this->settings->current());
    }

    /**
     * Host/port/username and feature flags only. Platform AMI/ARI secrets are
     * install-managed (seed from file) and must never be set or returned via this API.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveSettings(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.connection.write');
        $existing = $this->settings->current() ?? [];
        $amiHost = (string) ($payload['ami_host'] ?? $existing['ami_host'] ?? '127.0.0.1');
        $amiPort = (int) ($payload['ami_port'] ?? $existing['ami_port'] ?? 5038);
        $amiUser = (string) ($payload['ami_username'] ?? $existing['ami_username'] ?? 'captain');
        $ariUrl = (string) ($payload['ari_base_url'] ?? $existing['ari_base_url'] ?? 'http://127.0.0.1:8088');
        $ariUser = (string) ($payload['ari_username'] ?? $existing['ari_username'] ?? 'captain');
        $ariApp = (string) ($payload['ari_app'] ?? $existing['ari_app'] ?? 'captain');
        $this->validator->assert(
            ['ami_host' => $amiHost, 'ami_username' => $amiUser],
            ['ami_host' => ['required', 'string'], 'ami_username' => ['required', 'string']],
        );
        // Never accept secrets from the browser / dashboard.
        unset($payload['ami_secret'], $payload['ami_secret_enc'], $payload['ari_secret'], $payload['ari_secret_enc']);
        $this->settings->save([
            'ami_host' => $amiHost,
            'ami_port' => $amiPort,
            'ami_username' => $amiUser,
            'ami_secret_enc' => $existing['ami_secret_enc'] ?? null,
            'ami_events' => array_key_exists('ami_events', $payload)
                ? (!empty($payload['ami_events']) ? 1 : 0)
                : (int) ($existing['ami_events'] ?? 1),
            'ari_base_url' => $ariUrl,
            'ari_username' => $ariUser,
            'ari_secret_enc' => $existing['ari_secret_enc'] ?? null,
            'ari_app' => $ariApp,
            'apply_state' => (string) ($existing['apply_state'] ?? 'pending'),
            'last_error' => $existing['last_error'] ?? null,
        ]);
        $this->log->info('Asterisk', 'settings.save', 'AMI/ARI connectivity settings updated (secrets unchanged)');

        return $this->publicSettings($this->settings->current());
    }

    /**
     * @return array<string, mixed>
     */
    public function testConnection(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.connection.write');
        $ami = $this->ami->ping();
        $ari = $this->ari->ping();
        $this->log->info('Asterisk', 'connection.test', 'Test connection', ['ami' => $ami, 'ari' => $ari]);

        return ['ami' => $ami, 'ari' => $ari];
    }

    /**
     * Platform connection status for the admin dashboard. Never includes secrets.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.health.read');
        $row = $this->settings->current();
        $secretSet = is_string($row['ami_secret_enc'] ?? null) && $row['ami_secret_enc'] !== '';
        $amiUp = $secretSet && $this->ami->ping();
        $this->syncConnectivityAlert($amiUp, $secretSet);

        return [
            'ami' => $amiUp,
            'ami_secret_set' => $secretSet,
            'ami_events_enabled' => $row === null ? true : (int) ($row['ami_events'] ?? 1) === 1,
            'ami_host' => (string) ($row['ami_host'] ?? '127.0.0.1'),
            'ami_port' => (int) ($row['ami_port'] ?? 5038),
            'ami_username' => (string) ($row['ami_username'] ?? 'captain'),
            'ari' => $this->ari->ping(),
            'ari_secret_set' => is_string($row['ari_secret_enc'] ?? null) && ($row['ari_secret_enc'] ?? '') !== '',
            'event_lag' => $this->events->lag(),
            'configured' => $row !== null && $secretSet,
            'apply_state' => $row['apply_state'] ?? 'pending',
            'needs_apply' => $this->applyState->pending(),
            'secret_managed_by' => 'appliance',
        ];
    }

    /**
     * AMI is appliance-wide (system asterisk_settings), not per-tenant.
     * Publishes a platform alert for system admins when AMI is down; clears it when up.
     */
    public function syncConnectivityAlert(?bool $amiUp = null, ?bool $secretSet = null): void
    {
        if ($amiUp === null || $secretSet === null) {
            $row = $this->settings->current();
            $secretSet = is_string($row['ami_secret_enc'] ?? null) && $row['ami_secret_enc'] !== '';
            $amiUp = $secretSet && $this->ami->ping();
        }
        if ($amiUp) {
            $this->notifications->dismissByDedupeKey(self::AMI_DOWN_DEDUPE);

            return;
        }
        $body = !$secretSet
            ? 'AMI secret is not set on this appliance. Live registrations and Asterisk monitoring will not work until the secret is seeded in Asterisk settings.'
            : 'AMI is not responding. Check that Asterisk is running and manager credentials match Asterisk settings.';
        $this->notifications->publish(
            title: 'AMI not connected',
            body: $body,
            severity: NotificationSeverity::Critical,
            category: 'asterisk',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'asterisk',
            dedupeKey: self::AMI_DOWN_DEDUPE,
        );
    }

    /**
     * Lightweight Sync & Apply pending flag for the admin shell header.
     * Same permission as apply - no AMI/ARI pings.
     *
     * @return array{needs_apply: bool, apply_state: string}
     */
    public function applyStatus(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.config.apply');
        $row = $this->settings->current();

        return [
            'needs_apply' => $this->applyState->pending(),
            'apply_state' => (string) ($row['apply_state'] ?? 'pending'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'asterisk.config.apply');

        return $this->applyGeneratedConfig('http');
    }

    /**
     * Force Sync & Apply from the Captain CLI (no HTTP session / pending flag required).
     *
     * @return array<string, mixed>
     */
    public function applyFromCli(bool $keepFirewall = false): array
    {
        return $this->applyGeneratedConfig('cli', $keepFirewall);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyGeneratedConfig(string $via, bool $keepFirewall = false): array
    {
        try {
            $dir = $this->config->outputDirectory();
            $previousPjsip = PjsipObjectInventory::blobFromDirectory($dir);
            $previousModuleReload = $this->pjsipModuleReloadFingerprint($dir);
            $result = $this->config->apply();
            $nextPjsip = PjsipObjectInventory::blobFromDirectory($dir);
            $removed = PjsipObjectInventory::removed($previousPjsip, $nextPjsip);
            $stale = PjsipObjectInventory::staleForReload($previousPjsip, $nextPjsip);
            $liveOrphans = PjsipObjectInventory::liveOrphans(
                $nextPjsip,
                array_keys($this->ami->endpointStates()),
                array_keys($this->ami->outboundRegistrations() ?? []),
            );
            $reloadPjsipModule = $previousModuleReload !== $this->pjsipModuleReloadFingerprint($dir)
                || PjsipObjectInventory::removedRequiresPjsipModuleReload($removed)
                || PjsipObjectInventory::removedRequiresPjsipModuleReload($liveOrphans)
                || PjsipObjectInventory::phoneAuthNeedsModuleReload($previousPjsip, $nextPjsip);
            $regIds = [];
            foreach (PjsipObjectInventory::objects($nextPjsip) as $obj) {
                if ($obj['type'] === 'registration') {
                    $regIds[] = $obj['id'];
                }
            }
            $this->ami->runBatch(function () use ($removed, $stale, $liveOrphans, $regIds, $via, $reloadPjsipModule): void {
                $this->ami->destroyPjsipObjects(array_merge($removed, $stale, $liveOrphans));
                $this->ami->reloadGeneratedConfig(true, $reloadPjsipModule);
                $this->ami->sendOutboundRegisters($regIds);
                try {
                    $this->presenceRehydrate->rehydrateIntoAsterisk();
                } catch (\Throwable $e) {
                    $this->log->warning('Asterisk', 'config.apply', 'Presence rehydrate failed', [
                        'via' => $via,
                        'error' => $e->getMessage(),
                    ]);
                }
                foreach ($this->featureStateRehydrates as $rehydrate) {
                    try {
                        $rehydrate->rehydrateIntoAsterisk();
                    } catch (\Throwable $e) {
                        $this->log->warning('Asterisk', 'config.apply', 'Feature state rehydrate failed', [
                            'via' => $via,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
            // Soft `pjsip reload` can leave files on disk but zero live endpoints.
            // Recover in Apply - do not require an operator SSH module reload.
            if (!$reloadPjsipModule
                && PjsipObjectInventory::generatedEndpointsMissingFromLive(
                    $nextPjsip,
                    array_keys($this->ami->endpointStates()),
                )) {
                $this->log->warning('Asterisk', 'config.apply', 'PJSIP soft reload left generated endpoints unloaded. Module-reloading res_pjsip', [
                    'via' => $via,
                ]);
                $this->ami->reloadGeneratedConfig(true, true);
                $this->ami->sendOutboundRegisters($regIds);
            }
            $connectivity = $this->keepConnectivity();
            $connectivity['apply_state'] = 'applied';
            $connectivity['last_error'] = null;
            $this->settings->save($connectivity);
            $this->applyState->markApplied();
            $this->rtpFirewall->sync(true, $keepFirewall);
            $this->log->info('Asterisk', 'config.apply', 'Generated Asterisk config applied', [
                'files' => $result['files'],
                'via' => $via,
            ]);

            return $result + [
                'needs_apply' => $this->applyState->pending(),
            ];
        } catch (ValidationException $e) {
            $first = '';
            foreach ($e->errors() as $messages) {
                if ($messages !== []) {
                    $first = (string) $messages[0];
                    break;
                }
            }
            $connectivity = $this->keepConnectivity();
            $connectivity['apply_state'] = 'failed';
            $connectivity['last_error'] = $first !== '' ? $first : $e->getMessage();
            $this->settings->save($connectivity);
            $this->log->error('Asterisk', 'config.apply', 'Apply failed', ['via' => $via]);
            throw $e;
        } catch (\Throwable $e) {
            $connectivity = $this->keepConnectivity();
            $connectivity['apply_state'] = 'failed';
            $connectivity['last_error'] = $e->getMessage();
            $this->settings->save($connectivity);
            $this->log->error('Asterisk', 'config.apply', 'Apply failed', ['via' => $via]);
            throw new ValidationException(['apply' => [$e->getMessage()]]);
        }
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function publicSettings(?array $row): array
    {
        if ($row === null) {
            return [
                'ami_host' => '127.0.0.1',
                'ami_port' => 5038,
                'ami_username' => 'captain',
                'ami_secret_set' => false,
                'ami_events' => true,
                'ari_base_url' => 'http://127.0.0.1:8088',
                'ari_username' => 'captain',
                'ari_secret_set' => false,
                'ari_app' => 'captain',
                'apply_state' => 'pending',
            ];
        }

        return [
            'ami_host' => $row['ami_host'],
            'ami_port' => (int) $row['ami_port'],
            'ami_username' => $row['ami_username'],
            'ami_secret_set' => is_string($row['ami_secret_enc'] ?? null) && $row['ami_secret_enc'] !== '',
            'ami_events' => (int) $row['ami_events'] === 1,
            'ari_base_url' => $row['ari_base_url'],
            'ari_username' => $row['ari_username'],
            'ari_secret_set' => is_string($row['ari_secret_enc'] ?? null) && $row['ari_secret_enc'] !== '',
            'ari_app' => $row['ari_app'],
            'apply_state' => $row['apply_state'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function keepConnectivity(): array
    {
        $row = $this->settings->current();
        if ($row === null) {
            return [
                'ami_host' => '127.0.0.1',
                'ami_port' => 5038,
                'ami_username' => 'captain',
                'ami_secret_enc' => null,
                'ami_events' => 1,
                'ari_base_url' => 'http://127.0.0.1:8088',
                'ari_username' => 'captain',
                'ari_secret_enc' => null,
                'ari_app' => 'captain',
            ];
        }
        unset($row['id'], $row['created_at'], $row['updated_at']);

        return $row;
    }

    /**
     * [global] plus UDP/TCP/TLS/WS transport bodies. `pjsip reload` does not
     * replace type=global (live identifier order stays stale) and does not drop
     * objects missing from conf. Module-reload res_pjsip when this fingerprint
     * changes, or when a trunk/anonymous object is removed (see Apply).
     */
    private function pjsipModuleReloadFingerprint(string $directory): string
    {
        $path = rtrim($directory, '/') . '/pjsip_transports_captain.conf';
        $blob = is_readable($path) ? (string) file_get_contents($path) : '';
        $global = '';
        if ($blob !== '' && preg_match('/^\[global\][\s\S]*?(?=^\[|\z)/m', $blob, $m) === 1) {
            $global = trim($m[0]);
        }

        // Own settings can add to a transport or a phone, which a soft reload skips.
        $customPath = rtrim($directory, '/') . '/pjsip_custom.conf';
        $custom = is_readable($customPath) ? (string) file_get_contents($customPath) : '';

        return $global . "\n--\n" . $this->pjsipTransportSectionsFromBlob($blob) . "\n--\n" . $custom;
    }

    /**
     * UDP/TCP/TLS/WS transport bodies only.
     */
    private function pjsipTransportSections(string $directory): string
    {
        $path = rtrim($directory, '/') . '/pjsip_transports_captain.conf';
        $blob = is_readable($path) ? (string) file_get_contents($path) : '';

        return $this->pjsipTransportSectionsFromBlob($blob);
    }

    private function pjsipTransportSectionsFromBlob(string $blob): string
    {
        if ($blob === '' || preg_match_all('/^\[transport-[^\]]+\][\s\S]*?(?=^\[|\z)/m', $blob, $m) < 1) {
            return '';
        }
        $parts = $m[0];
        sort($parts);

        return implode("\n", $parts);
    }
}
