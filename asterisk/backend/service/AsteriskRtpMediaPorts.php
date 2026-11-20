<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Telephony\DefaultRtpMediaPorts;
use CaptainPbx\CaptainCore\Telephony\RtpMediaPorts;
use CaptainPbx\Modules\Asterisk\Repository\GlobalSipRepository;

/**
 * Global SIP RTP range for Asterisk + Captain Shield (always-open media ports).
 */
final class AsteriskRtpMediaPorts implements RtpMediaPorts
{
    public function __construct(
        private readonly GlobalSipRepository $repo,
    ) {
    }

    public function range(): array
    {
        $row = $this->repo->current();
        $start = (int) ($row['rtp_start'] ?? DefaultRtpMediaPorts::START);
        $end = (int) ($row['rtp_end'] ?? DefaultRtpMediaPorts::END);
        if ($start < 1024 || $start > 65534) {
            $start = DefaultRtpMediaPorts::START;
        }
        if ($end <= $start || $end > 65535) {
            $end = max($start + 1, DefaultRtpMediaPorts::END);
        }

        return ['start' => $start, 'end' => $end];
    }

    public function firewallLabel(): string
    {
        $r = $this->range();

        return 'udp/' . $r['start'] . '-' . $r['end'];
    }
}
