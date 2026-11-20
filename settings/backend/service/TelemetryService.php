<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Settings\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;

final class TelemetryService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * @return array{enabled: bool, measurement_id: string, os: string, tenants: int, users: int}
     */
    public function snapshot(): array
    {
        $tenants = 0;
        $users = 0;
        $identity = $this->session->identity();
        if ($identity !== null) {
            try {
                $this->authorizer->authorize($identity, 'settings.read');
                $tenants = $this->safeCount('tenants_tenants');
                $users = $this->safeCount('users_profiles');
            } catch (\Throwable) {
                // Login / MFA / portal may still load the measurement id.
            }
        }

        return [
            'enabled' => $this->settings->gtagEnabled(),
            'measurement_id' => $this->settings->gtagMeasurementId(),
            'os' => PHP_OS_FAMILY,
            'tenants' => $tenants,
            'users' => $users,
        ];
    }

    private function safeCount(string $table): int
    {
        try {
            return $this->factory->global($table)->count();
        } catch (\Throwable) {
            return 0;
        }
    }
}
