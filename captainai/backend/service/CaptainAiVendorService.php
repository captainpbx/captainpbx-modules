<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Vendors\AiVendors;
use CaptainPbx\Modules\CaptainAi\Vendors\ExplainsProblems;
use CaptainPbx\Modules\CaptainAi\Vendors\PreparesVoiceAgents;
use CaptainPbx\Modules\CaptainAi\Vendors\RunsVoiceAgents;
use CaptainPbx\Modules\CaptainAi\Vendors\SpeaksText;
use RuntimeException;

final class CaptainAiVendorService
{
    private const NO_AGENTS = 'Voice agents need a vendor that supports them. Turn voice agents off for this vendor.';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
        private readonly AiVendors $registry,
    ) {
    }

    /**
     * Vendors operators can set up (logos are UI-side by driver id).
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->registry->catalog();
    }

    /** The vendor list behind this service, for code that needs one vendor's own abilities. */
    public function registry(): AiVendors
    {
        return $this->registry;
    }

    /** @return array<string, mixed>|null */
    public function catalogEntry(string $driver): ?array
    {
        $driver = strtolower(trim($driver));
        foreach ($this->catalog() as $entry) {
            if ($entry['driver'] === $driver) {
                return $entry;
            }
        }

        return null;
    }

    /** Whether a driver can do one job: stt, speech or voice_agents. */
    public function supports(string $driver, string $feature): bool
    {
        return $this->registry->can($driver, $feature);
    }

    public function defaultModel(string $driver): string
    {
        return (string) ($this->catalogEntry($driver)['default_model'] ?? '');
    }

    /** @return list<array<string, mixed>> */
    public function listPublic(): array
    {
        $out = [];
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            $out[] = $this->publicRow($row);
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $a['label'], (string) $b['label']));

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $driver = strtolower(trim((string) ($payload['driver'] ?? '')));
        $entry = $this->catalogEntry($driver);
        if ($entry === null || !$this->supports($driver, 'stt')) {
            throw new RuntimeException('This vendor is not supported yet');
        }
        if (!empty($payload['voice_agents']) && !$this->supports($driver, 'voice_agents')) {
            throw new RuntimeException(self::NO_AGENTS);
        }
        if ($this->findRowByDriver($driver) !== null) {
            throw new RuntimeException('This vendor is already configured — edit the existing entry');
        }
        $apiKey = trim((string) ($payload['api_key'] ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('API key is required');
        }
        $isDefault = !empty($payload['is_default']);
        $id = $this->factory->system('captainai_vendors')->insert([
            'driver' => $driver,
            'label' => trim((string) ($payload['label'] ?? '')) ?: (string) $entry['name'],
            'enabled' => !isset($payload['enabled']) || !empty($payload['enabled']) ? 1 : 0,
            'config_enc' => $this->secrets->encrypt(json_encode(['api_key' => $apiKey], JSON_THROW_ON_ERROR)),
            'model' => trim((string) ($payload['model'] ?? '')) ?: (string) $entry['default_model'],
            'language' => trim((string) ($payload['language'] ?? 'en')) ?: 'en',
            'diarize' => 1,
            'is_default' => $isDefault ? 1 : 0,
            'voice_agents' => !empty($payload['voice_agents']) ? 1 : 0,
            ...($new = $this->settingsPatch($driver, $payload)),
            ...$this->prepared($driver, $apiKey, !empty($payload['voice_agents']), $new, []),
        ]);

        if ($isDefault) {
            $this->clearDefaults($id);
        }

        return $this->publicRow($this->factory->system('captainai_vendors')->find($id) ?? ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $row = $this->factory->system('captainai_vendors')->find($id);
        if ($row === null) {
            throw new RuntimeException('Unknown vendor');
        }
        $patch = $this->settingsPatch(strtolower((string) ($row['driver'] ?? '')), $payload);
        foreach (['label', 'model', 'language'] as $k) {
            if (array_key_exists($k, $payload)) {
                $patch[$k] = trim((string) $payload[$k]);
            }
        }
        if (array_key_exists('enabled', $payload)) {
            $patch['enabled'] = !empty($payload['enabled']) ? 1 : 0;
        }
        if (array_key_exists('voice_agents', $payload)) {
            if (!empty($payload['voice_agents']) && !$this->supports((string) ($row['driver'] ?? ''), 'voice_agents')) {
                throw new RuntimeException(self::NO_AGENTS);
            }
            $patch['voice_agents'] = !empty($payload['voice_agents']) ? 1 : 0;
        }
        // Diarization is always on with transcription (not operator-configurable).
        $patch['diarize'] = 1;
        if (array_key_exists('is_default', $payload) && !empty($payload['is_default'])) {
            $patch['is_default'] = 1;
        }
        if (array_key_exists('api_key', $payload) && trim((string) $payload['api_key']) !== '') {
            $patch['config_enc'] = $this->secrets->encrypt(json_encode([
                'api_key' => trim((string) $payload['api_key']),
            ], JSON_THROW_ON_ERROR));
        }
        $next = $patch + $row;
        $patch += $this->prepared(
            strtolower((string) $row['driver']),
            (string) ($this->decryptConfig($next)['api_key'] ?? ''),
            !empty($next['voice_agents']) && !empty($next['enabled']),
            $next,
            $row,
        );
        if (!empty($patch['is_default'])) {
            $this->clearDefaults($id);
        }
        $this->factory->system('captainai_vendors')->update($id, $patch);

        return $this->publicRow($this->factory->system('captainai_vendors')->find($id) ?? $row);
    }

    public function delete(string $id): void
    {
        $row = $this->factory->system('captainai_vendors')->find($id);
        $vendor = $row !== null ? $this->registry->agents((string) $row['driver']) : null;
        if ($vendor instanceof PreparesVoiceAgents) {
            $vendor->removeSetup((string) ($this->decryptConfig($row)['api_key'] ?? ''), self::state($row));
        }
        $this->factory->system('captainai_vendors')->delete($id);
    }

    public function defaultDriver(): ?AiSttDriver
    {
        $row = $this->defaultRow();
        if ($row === null) {
            return null;
        }

        return $this->driverForRow($row);
    }

    /** @return array<string, mixed>|null */
    public function defaultRow(): ?array
    {
        $fallback = null;
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            if (!empty($row['is_default'])) {
                return $row;
            }
            $fallback ??= $row;
        }

        return $fallback;
    }

    /**
     * Decrypted API key of the default enabled vendor, with its driver id. Null when none is set up.
     *
     * @return array{driver: string, api_key: string, row: array<string, mixed>}|null
     */
    public function defaultCredentials(): ?array
    {
        $row = $this->defaultRow();
        if ($row === null) {
            return null;
        }
        $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
        if ($key === '') {
            return null;
        }

        return ['driver' => strtolower((string) ($row['driver'] ?? '')), 'api_key' => $key, 'row' => $row];
    }

    /**
     * Vendor used for text-to-speech: the default, unless it cannot speak; then the first enabled one that can.
     *
     * @return array{driver: string, api_key: string, row: array<string, mixed>, vendor: SpeaksText}|null
     */
    public function speechCredentials(): ?array
    {
        $default = $this->defaultRow();
        $rows = $default !== null ? [$default] : [];
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            if (!empty($row['enabled'])) {
                $rows[] = $row;
            }
        }
        foreach ($rows as $row) {
            $vendor = $this->registry->speech((string) ($row['driver'] ?? ''));
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            if ($vendor !== null && $key !== '') {
                return ['driver' => $vendor->id(), 'api_key' => $key, 'row' => $row, 'vendor' => $vendor];
            }
        }

        return null;
    }

    /**
     * Vendor used for voice agents. Null until one is switched on for them.
     *
     * @return array{driver: string, api_key: string, settings: array<string, string>, state: array<string, mixed>, vendor: RunsVoiceAgents}|null settings has the vendor defaults filled in
     */
    public function agentCredentials(): ?array
    {
        return $this->agentVendors()[0] ?? null;
    }

    /**
     * Every vendor switched on for voice agents, the default one first. The others stand by.
     *
     * @param bool $planned also vendors that could run agents but are not switched on for them yet
     * @return list<array{driver: string, api_key: string, settings: array<string, string>, state: array<string, mixed>, vendor: RunsVoiceAgents}>
     */
    public function agentVendors(bool $planned = false): array
    {
        $out = [];
        $rows = $this->factory->system('captainai_vendors')->where(['enabled' => 1] + ($planned ? [] : ['voice_agents' => 1]));
        usort($rows, static fn (array $a, array $b): int => (int) !empty($b['is_default']) <=> (int) !empty($a['is_default']));
        foreach ($rows as $row) {
            $vendor = $this->registry->agents((string) $row['driver']);
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            $state = self::state($row);
            if ($vendor !== null && $key !== '' && ($planned || $state !== [] || !$vendor instanceof PreparesVoiceAgents)) {
                $out[] = ['driver' => $vendor->id(), 'api_key' => $key, 'settings' => AiVendors::settings($vendor, self::savedSettings($row)), 'state' => $state, 'vendor' => $vendor];
            }
        }

        return $out;
    }

    /** Why this vendor does not work with the saved key right now; empty when unknown. Asks the vendor. */
    public function problemOf(string $driver): string
    {
        $vendor = $this->registry->get($driver);
        foreach ($vendor instanceof ExplainsProblems ? $this->factory->system('captainai_vendors')->where(['driver' => $driver, 'enabled' => 1]) : [] as $row) {
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');

            return $key === '' ? ExplainsProblems::BAD_KEY : $vendor->whyRefused($key);
        }

        return '';
    }

    /**
     * Keeps what vendors need on their side up to date: after a software update, and once an hour in
     * case somebody changed or removed it there. Runs in the minute job.
     *
     * @return list<string> problems, in words
     */
    public function refreshSetups(?int $now = null): array
    {
        $now ??= time();
        $problems = [];
        foreach ($this->factory->system('captainai_vendors')->where(['enabled' => 1, 'voice_agents' => 1]) as $row) {
            $state = self::state($row);
            $vendor = $this->registry->agents((string) $row['driver']);
            if (!$vendor instanceof PreparesVoiceAgents) {
                continue;
            }
            $fresh = ($state['version'] ?? '') === $vendor->setupVersion(AiVendors::settings($vendor, self::savedSettings($row)));
            $tried = json_decode((string) ($row['agent_state'] ?? ''), true);
            if ($now - (int) ($tried['at'] ?? 0) < ($fresh ? 3600 : 300)) {
                continue;
            }
            try {
                $patch = $this->prepared($vendor->id(), (string) ($this->decryptConfig($row)['api_key'] ?? ''), true, $row, $row, $now);
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();
                // Not again every minute.
                $patch = ['agent_state' => json_encode(['at' => $now] + $state, JSON_THROW_ON_ERROR)];
            }
            $this->factory->system('captainai_vendors')->update((string) $row['id'], $patch);
        }

        return $problems;
    }

    /**
     * Makes the vendor ready before voice agents are switched on, so a problem shows on the screen and not in a call.
     *
     * @param array<string, mixed> $next the row as it will be saved
     * @param array<string, mixed> $old the row as it is
     * @return array{agent_state?: string}
     */
    private function prepared(string $driver, string $key, bool $on, array $next, array $old, ?int $now = null): array
    {
        $vendor = $this->registry->agents($driver);
        if (!$on || $key === '' || !$vendor instanceof PreparesVoiceAgents) {
            return [];
        }
        $settings = AiVendors::settings($vendor, self::savedSettings($next));
        $state = self::state($old);
        // Renaming a vendor or the like needs nothing from it.
        if ($now === null && !empty($old['voice_agents']) && !empty($old['enabled']) && ($next['config_enc'] ?? '') === ($old['config_enc'] ?? '') && ($state['version'] ?? '') === $vendor->setupVersion($settings)) {
            return [];
        }
        $state = $vendor->setup($key, $settings, $state);

        return ['agent_state' => json_encode(['version' => $vendor->setupVersion($settings), 'at' => $now ?? time()] + $state, JSON_THROW_ON_ERROR)];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> empty until the vendor is ready */
    private static function state(array $row): array
    {
        $state = json_decode((string) ($row['agent_state'] ?? ''), true);

        return is_array($state) && isset($state['version']) ? $state : [];
    }

    /** @return list<array{driver: string, api_key: string, state: array<string, mixed>}> vendors whose own usage report can be read */
    public function checkable(): array
    {
        $out = [];
        foreach ($this->factory->system('captainai_vendors')->where(['enabled' => 1]) as $row) {
            $vendor = $this->registry->usage((string) $row['driver']);
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            if ($vendor !== null && $key !== '') {
                $out[] = ['driver' => $vendor->id(), 'api_key' => $key, 'state' => self::state($row)];
            }
        }

        return $out;
    }

    public function driverOf(string $id): string
    {
        $row = $this->factory->system('captainai_vendors')->find($id) ?? throw new RuntimeException('Unknown vendor');

        return strtolower((string) ($row['driver'] ?? ''));
    }

    /** The saved key of one vendor. Never sent to a browser. */
    public function keyOf(string $id): string
    {
        $row = $this->factory->system('captainai_vendors')->find($id) ?? throw new RuntimeException('Unknown vendor');

        return (string) ($this->decryptConfig($row)['api_key'] ?? '');
    }

    /**
     * Agent settings as saved, without defaults.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function savedSettings(array $row): array
    {
        $saved = json_decode((string) ($row['agent_settings'] ?? ''), true);

        return is_array($saved) ? $saved : [];
    }

    /**
     * The agent_settings column from what an operator sent. Empty values go back to the vendor default.
     *
     * @param array<string, mixed> $payload
     * @return array<string, ?string>
     */
    private function settingsPatch(string $driver, array $payload): array
    {
        $in = $payload['agent_settings'] ?? null;
        $vendor = $this->registry->agents($driver);
        if (!is_array($in) || $vendor === null) {
            return [];
        }
        $clean = AiVendors::cleanSettings($vendor, $in);

        return ['agent_settings' => $clean !== [] ? json_encode($clean, JSON_THROW_ON_ERROR) : null];
    }

    /** @param array<string, mixed> $row */
    public function driverForRow(array $row): AiSttDriver
    {
        $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');

        return $this->registry->transcription((string) ($row['driver'] ?? ''))->transcriber($key);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decryptConfig(array $row): array
    {
        $enc = (string) ($row['config_enc'] ?? '');
        if ($enc === '') {
            return [];
        }
        try {
            $decoded = json_decode($this->secrets->decrypt($enc), true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function findRowByDriver(string $driver): ?array
    {
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            if (strtolower((string) ($row['driver'] ?? '')) === $driver) {
                return $row;
            }
        }

        return null;
    }

    private function clearDefaults(string $except): void
    {
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            if (!empty($row['is_default']) && (string) $row['id'] !== $except) {
                $this->factory->system('captainai_vendors')->update((string) $row['id'], ['is_default' => 0]);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'driver' => (string) ($row['driver'] ?? ''),
            'label' => (string) ($row['label'] ?? ''),
            'enabled' => !empty($row['enabled']),
            'model' => (string) ($row['model'] ?? '') ?: $this->defaultModel((string) ($row['driver'] ?? '')),
            'language' => (string) ($row['language'] ?? 'en'),
            'diarize' => !empty($row['diarize']),
            'is_default' => !empty($row['is_default']),
            'voice_agents' => !empty($row['voice_agents']),
            'agent_settings' => ($agents = $this->registry->agents((string) ($row['driver'] ?? ''))) !== null ? AiVendors::settings($agents, self::savedSettings($row)) : [],
            'has_api_key' => trim((string) ($row['config_enc'] ?? '')) !== '',
        ];
    }
}
