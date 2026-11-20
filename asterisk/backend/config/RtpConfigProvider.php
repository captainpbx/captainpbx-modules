<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\Modules\Asterisk\Service\GlobalSipService;

/**
 * Generates rtp_captain.conf - bare [general] keys for #tryinclude inside rtp.conf.
 */
final class RtpConfigProvider implements ConfigProvider
{
    public function __construct(
        private readonly GlobalSipService $globalSip,
    ) {
    }

    public function fragments(): array
    {
        $cfg = $this->globalSip->compile();
        $body = "; CaptainPBX generated RTP / ICE — do not edit\n";
        $body .= "; Included from inside rtp.conf general section\n";
        $body .= 'rtpstart=' . (int) $cfg['rtp_start'] . "\n";
        $body .= 'rtpend=' . (int) $cfg['rtp_end'] . "\n";
        $ice = (bool) $cfg['ice_support'];
        $stun = trim((string) ($cfg['stun_addr'] ?? ''));
        $asteriskStun = !empty($cfg['asterisk_stun']);
        $body .= 'icesupport=' . ($ice ? 'yes' : 'no') . "\n";

        if ($ice && $asteriskStun && $stun !== '') {
            $body .= 'stunaddr=' . $this->safe($stun) . "\n";
        }
        if ($cfg['ice_support'] && $cfg['turn_addr'] !== '') {
            $body .= 'turnaddr=' . $this->safe($cfg['turn_addr']) . "\n";
            if ($cfg['turn_username'] !== '') {
                $body .= 'turnusername=' . $this->safe($cfg['turn_username']) . "\n";
            }
            if ($cfg['turn_password'] !== '') {
                $body .= 'turnpassword=' . $this->safe($cfg['turn_password']) . "\n";
            }
        }

        return [new ConfigFragment('rtp_captain.conf', $body, 'asterisk')];
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ';', '#'], '', $value);
    }
}
