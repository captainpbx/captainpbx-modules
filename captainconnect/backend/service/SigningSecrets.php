<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Security\SecretBox;

/** App signing secrets are stored encrypted; this opens and seals them. */
final class SigningSecrets
{
    public function __construct(
        private readonly SecretBox $box,
    ) {
    }

    public function seal(string $plain): string
    {
        return $this->box->encrypt($plain);
    }

    public function open(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        return $this->box->isEncrypted($stored) ? $this->box->decrypt($stored) : $stored;
    }
}
