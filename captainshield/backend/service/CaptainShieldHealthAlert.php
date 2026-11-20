<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Service;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Notification\PlatformHealthAlert;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Platform Watch / notification-center alerts when nftables or the SIP chain is unhealthy.
 * Operator path: open Captain Shield and Re-apply live firewall (clears the alert when healthy).
 */
final class CaptainShieldHealthAlert implements PlatformHealthAlert
{
    public const DEDUPE_NFT = 'captainshield.nft.down';
    public const DEDUPE_SIP = 'captainshield.sip.chain';
    public const DEDUPE_GEO = 'captainshield.geo.load';
    public const HREF = '/captain-shield';
    public const ACTION = 'Open Captain Shield';

    public function __construct(
        private readonly SystemAgent $agent,
        private readonly NotificationCenter $notifications,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    public function sync(): void
    {
        if ($this->environment === 'test') {
            return;
        }
        if (!$this->agent->available()) {
            return;
        }
        $this->applyLive($this->inspect());
    }

    /**
     * @param array{ok: bool|null, chain: string, allow_accept: bool|null, drop_packets: int, detail: string, geo_load?: string, geo_message?: string} $live
     */
    public function syncFromLive(array $live, bool $agentAvailable): void
    {
        if ($this->environment === 'test') {
            return;
        }
        if (!$agentAvailable) {
            return;
        }
        $this->applyLive($live);
    }

    /**
     * @param array{ok: bool|null, chain: string, allow_accept: bool|null, drop_packets: int, detail: string, geo_load?: string, geo_message?: string} $live
     */
    private function applyLive(array $live): void
    {
        $chain = (string) ($live['chain'] ?? 'unknown');
        $ok = $live['ok'] ?? null;
        if ($ok === true && $chain === 'ok') {
            $this->notifications->dismissByDedupeKey(self::DEDUPE_NFT);
            $this->notifications->dismissByDedupeKey(self::DEDUPE_SIP);
        } elseif ($ok === null && ($chain === 'unknown' || $chain === '')) {
            $this->applyGeo($live);

            return;
        } elseif ($chain === 'missing') {
            $this->notifications->dismissByDedupeKey(self::DEDUPE_SIP);
            $this->publish(
                self::DEDUPE_NFT,
                'Host firewall is not running',
                'nftables has no Captain Shield SIP chain. Phones cannot register. Open Captain Shield and click Re-apply live firewall.',
            );
        } elseif (in_array($chain, ['drop_only', 'drop_before_allow'], true) || $ok === false) {
            $this->notifications->dismissByDedupeKey(self::DEDUPE_NFT);
            $label = $chain !== '' && $chain !== 'unknown' ? $chain : 'unhealthy';
            $this->publish(
                self::DEDUPE_SIP,
                'SIP firewall is blocking phones',
                'The live SIP firewall is dropping new packets before the allow list (sip_chain='
                . $label
                . '). Open Captain Shield and click Re-apply live firewall.',
            );
        } else {
            $this->notifications->dismissByDedupeKey(self::DEDUPE_NFT);
            $this->notifications->dismissByDedupeKey(self::DEDUPE_SIP);
        }
        $this->applyGeo($live);
    }

    /**
     * @param array{geo_load?: string, geo_message?: string} $live
     */
    private function applyGeo(array $live): void
    {
        $state = (string) ($live['geo_load'] ?? '');
        if ($state === 'failed') {
            $detail = trim((string) ($live['geo_message'] ?? ''));
            $body = 'The allow list is already active. The country filter did not finish loading.';
            if ($detail !== '') {
                $body .= ' ' . $detail;
            }
            $body .= ' Open Captain Shield and click Re-apply live firewall.';
            $this->publish(
                self::DEDUPE_GEO,
                'Country filter did not finish',
                $body,
                NotificationSeverity::Warning,
            );

            return;
        }
        if (in_array($state, ['ok', 'off', 'loading', ''], true)) {
            $this->notifications->dismissByDedupeKey(self::DEDUPE_GEO);
        }
    }

    /**
     * @return array{ok: bool|null, chain: string, allow_accept: bool|null, drop_packets: int, detail: string, geo_load: string, geo_message: string}
     */
    private function inspect(): array
    {
        $result = $this->agent->call('firewall.inspect', []);
        $chain = (string) ($result->data['sip_chain'] ?? '');
        if ($chain === '') {
            $chain = $result->ok ? 'ok' : 'unknown';
        }
        $allowRaw = $result->data['sip_allow_accept'] ?? null;
        $allow = null;
        if ($allowRaw === true || $allowRaw === 'yes' || $allowRaw === '1') {
            $allow = true;
        } elseif ($allowRaw === false || $allowRaw === 'no' || $allowRaw === '0') {
            $allow = false;
        }
        $drop = $result->data['sip_drop_packets'] ?? 0;
        $dropPackets = is_numeric($drop) ? (int) $drop : 0;
        $ok = $chain === 'ok' && $result->ok;
        if ($chain === 'unknown' && !$result->ok && $result->error !== null) {
            $ok = null;
        }

        $geoLoad = (string) ($result->data['geo_load'] ?? '');
        if (!in_array($geoLoad, ['off', 'loading', 'ok', 'failed'], true)) {
            $geoLoad = '';
        }

        return [
            'ok' => $ok,
            'chain' => $chain,
            'allow_accept' => $allow,
            'drop_packets' => $dropPackets,
            'detail' => $result->ok ? $result->message : ($result->error ?? $result->message),
            'geo_load' => $geoLoad,
            'geo_message' => (string) ($result->data['geo_load_message'] ?? ''),
        ];
    }

    private function publish(string $dedupeKey, string $title, string $body, NotificationSeverity $severity = NotificationSeverity::Critical): void
    {
        $this->notifications->publish(
            title: $title,
            body: $body,
            severity: $severity,
            category: 'captainshield',
            recipientUserId: null,
            subjectTenantId: null,
            sourceModule: 'captainshield',
            dedupeKey: $dedupeKey,
            meta: [
                'href' => self::HREF,
                'action' => self::ACTION,
            ],
        );
    }
}
