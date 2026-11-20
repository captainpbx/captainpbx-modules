<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Telephony\BrowserIceServers;

/**
 * Maps Global SIP STUN/TURN into browser RTCIceServer entries.
 */
final class GlobalSipBrowserIceServers implements BrowserIceServers
{
    public function __construct(
        private readonly GlobalSipService $globalSip,
    ) {
    }

    public function forBrowser(): array
    {
        $cfg = $this->globalSip->compile();
        $out = [];

        $stun = $this->toIceUrl((string) ($cfg['stun_addr'] ?? ''), 'stun');
        if ($stun !== null) {
            $out[] = ['urls' => [$stun]];
        }

        $turn = $this->toIceUrl((string) ($cfg['turn_addr'] ?? ''), 'turn');
        if ($turn !== null) {
            $entry = ['urls' => [$turn]];
            $user = trim((string) ($cfg['turn_username'] ?? ''));
            $pass = (string) ($cfg['turn_password'] ?? '');
            if ($user !== '') {
                $entry['username'] = $user;
                $entry['credential'] = $pass;
            }
            $out[] = $entry;
        }

        return $out;
    }

    private function toIceUrl(string $addr, string $scheme): ?string
    {
        $addr = trim($addr);
        if ($addr === '') {
            return null;
        }
        if (preg_match('/^(stun|stuns|turn|turns):/i', $addr) === 1) {
            return $addr;
        }
        // host or host:port from Global SIP → ICE URL
        if (preg_match('/^[\x21-\x7E]{1,253}$/', $addr) !== 1) {
            return null;
        }

        return $scheme . ':' . $addr;
    }
}
