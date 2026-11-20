<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Telephony\ApplianceMediaAddress;

/** Publishes Global SIP / boot-hint media address for WebRTC endpoints. */
final class AsteriskApplianceMediaAddress implements ApplianceMediaAddress
{
    public function __construct(
        private readonly GlobalSipService $globalSip,
    ) {
    }

    public function ipv4(): string
    {
        return $this->globalSip->resolveMediaAddress();
    }
}
