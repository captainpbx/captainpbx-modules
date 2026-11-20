<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Ami;

use CaptainPbx\Modules\Asterisk\Repository\SettingsRepository;
use CaptainPbx\CaptainCore\Asterisk\AmiConnectionConfig;
use CaptainPbx\CaptainCore\Security\SecretBox;

final class AsteriskAmiConnectionConfig implements AmiConnectionConfig
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly SecretBox $secrets,
    ) {
    }

    public function host(): string
    {
        $row = $this->settings->current();

        return (string) ($row['ami_host'] ?? '127.0.0.1');
    }

    public function port(): int
    {
        $row = $this->settings->current();

        return (int) ($row['ami_port'] ?? 5038);
    }

    public function username(): string
    {
        $row = $this->settings->current();

        return (string) ($row['ami_username'] ?? 'captain');
    }

    public function secret(): ?string
    {
        $row = $this->settings->current();
        $enc = $row['ami_secret_enc'] ?? null;
        if (!is_string($enc) || $enc === '') {
            return null;
        }
        try {
            return $this->secrets->decrypt($enc);
        } catch (\Throwable) {
            return null;
        }
    }

    public function eventsEnabled(): bool
    {
        $row = $this->settings->current();
        if ($row === null) {
            return true;
        }

        return (int) ($row['ami_events'] ?? 1) === 1;
    }

    public function isConfigured(): bool
    {
        return $this->secret() !== null;
    }
}
