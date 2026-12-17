<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/**
 * A voice agent vendor where something must exist on the account before the first call. Captain makes it
 * when an operator switches voice agents on and keeps it up to date. The state goes into agentConnection().
 */
interface PreparesVoiceAgents extends RunsVoiceAgents
{
    /**
     * Changes when the setup must be made again, for example after a software update.
     *
     * @param array<string, string> $settings
     */
    public function setupVersion(array $settings): string;

    /**
     * Makes or updates the setup. Safe to repeat.
     *
     * @param array<string, string> $settings
     * @param array<string, mixed> $state what the last call returned, empty the first time
     * @return array<string, mixed> kept with the vendor
     * @throws \RuntimeException with a message for the operator
     */
    public function setup(string $apiKey, array $settings, array $state): array;

    /** Takes the setup away again. Never throws. @param array<string, mixed> $state */
    public function removeSetup(string $apiKey, array $state): void;
}
