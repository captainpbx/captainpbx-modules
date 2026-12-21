<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Telephony\RtpMediaPorts;

/**
 * Keeps Captain Shield firewall media ports aligned with Global SIP RTP range.
 * RTP is always accepted (not IP-whitelisted) so calls have media after SIP is allowed.
 */
final class RtpFirewallSync
{
    public function __construct(
        private readonly RtpMediaPorts $rtp,
        private readonly TenantMediaPaths $paths,
        private readonly SystemAgent $agent,
        private readonly AppLogger $log,
    ) {
    }

    /**
     * Write desired/rtp.json and ask the system agent to reload nftables.
     *
     * @param bool $onlyWhenChanged skip the reload, which takes seconds, when the range is the same
     */
    public function sync(bool $applyFirewall = true, bool $onlyWhenChanged = false): void
    {
        $range = $this->rtp->range();
        $dir = rtrim($this->paths->dataRoot(), '/') . '/captainshield/desired';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $payload = [
            'start' => $range['start'],
            'end' => $range['end'],
            'always_open' => true,
            'source' => 'asterisk.global_sip',
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        $path = $dir . '/rtp.json';
        if ($onlyWhenChanged && @file_get_contents($path) === $json) {
            return;
        }
        if (@file_put_contents($path, $json) === false) {
            $this->log->warning('Asterisk', 'rtp.firewall_sync', 'Could not write captainshield desired/rtp.json');

            return;
        }
        @chmod($path, 0664);

        if (!$applyFirewall || !$this->agent->available()) {
            return;
        }
        $result = $this->agent->call('firewall.apply');
        if ($result->ok) {
            return;
        }
        $err = trim((string) ($result->error ?? $result->message));
        if ($err === 'forbidden') {
            $this->log->warning('Asterisk', 'rtp.firewall_sync', 'RTP range saved; firewall apply was refused (need captain or root on the system-agent socket)', [
                'error' => $err,
            ]);

            return;
        }
        if ($err === 'timeout' || str_contains($err, 'timed out') || str_contains($err, 'did not finish')) {
            $this->log->warning('Asterisk', 'rtp.firewall_sync', 'RTP range saved; firewall apply did not finish in time (not confirmed)', [
                'error' => $err,
            ]);

            return;
        }
        $this->log->warning('Asterisk', 'rtp.firewall_sync', 'RTP range saved; firewall apply failed', [
            'error' => $err !== '' ? $err : 'Captain Shield apply failed',
        ]);
    }
}
