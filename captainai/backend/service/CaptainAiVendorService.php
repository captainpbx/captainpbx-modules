<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Transcription\SttDriverFactory;
use RuntimeException;

final class CaptainAiVendorService
{
    private const NO_AGENTS = 'Voice agents need a vendor that supports them. Turn voice agents off for this vendor.';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
        private readonly SttDriverFactory $drivers,
    ) {
    }

    /**
     * Catalog of STT vendors operators can configure (logos are UI-side by driver id).
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return [
            [
                'driver' => 'deepgram',
                'name' => 'Deepgram',
                'blurb' => 'Nova speech-to-text with diarization. First supported Captain AI vendor.',
                'available' => true,
                'stt' => true,
                'speech' => true,
                'voice_agents' => true,
                'default_model' => 'nova-3',
                'models' => ['nova-3', 'nova-2', 'nova-2-phonecall'],
            ],
            [
                'driver' => 'elevenlabs',
                'name' => 'ElevenLabs',
                'blurb' => 'Scribe speech-to-text with speaker labels, and text-to-speech with the voices on your account. Voice agents stay on another vendor for now.',
                'available' => true,
                'stt' => true,
                'speech' => true,
                'voice_agents' => false,
                'default_model' => 'scribe_v2',
                'models' => ['scribe_v2', 'scribe_v3'],
            ],
            [
                'driver' => 'openai',
                'name' => 'OpenAI Whisper',
                'blurb' => 'Whisper-class transcription via API. Coming in a later Captain AI release.',
                'available' => false,
                'stt' => false,
                'speech' => false,
                'voice_agents' => false,
                'default_model' => '',
                'models' => [],
            ],
            [
                'driver' => 'google',
                'name' => 'Google Speech-to-Text',
                'blurb' => 'Cloud Speech-to-Text. Coming in a later Captain AI release.',
                'available' => false,
                'stt' => false,
                'speech' => false,
                'voice_agents' => false,
                'default_model' => '',
                'models' => [],
            ],
            [
                'driver' => 'amazon',
                'name' => 'Amazon Transcribe',
                'blurb' => 'AWS Transcribe. Coming in a later Captain AI release.',
                'available' => false,
                'stt' => false,
                'speech' => false,
                'voice_agents' => false,
                'default_model' => '',
                'models' => [],
            ],
        ];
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
        $entry = $this->catalogEntry($driver);

        return $entry !== null && !empty($entry['available']) && !empty($entry[$feature]);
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
        $driver = strtolower(trim((string) ($payload['driver'] ?? 'deepgram')));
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
        if ($isDefault) {
            $this->clearDefaults();
        }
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
            ...self::models($payload),
            ...self::prices($payload),
        ]);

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
        $patch = self::models($payload) + self::prices($payload);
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
            $this->clearDefaults();
            $patch['is_default'] = 1;
        }
        if (array_key_exists('api_key', $payload) && trim((string) $payload['api_key']) !== '') {
            $patch['config_enc'] = $this->secrets->encrypt(json_encode([
                'api_key' => trim((string) $payload['api_key']),
            ], JSON_THROW_ON_ERROR));
        }
        if ($patch !== []) {
            $this->factory->system('captainai_vendors')->update($id, $patch);
        }

        return $this->publicRow($this->factory->system('captainai_vendors')->find($id) ?? $row);
    }

    public function delete(string $id): void
    {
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
     * @return array{driver: string, api_key: string, row: array<string, mixed>}|null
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
            $driver = strtolower((string) ($row['driver'] ?? ''));
            if (!$this->supports($driver, 'speech')) {
                continue;
            }
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            if ($key !== '') {
                return ['driver' => $driver, 'api_key' => $key, 'row' => $row];
            }
        }

        return null;
    }

    /**
     * Vendor used for voice agents. Null until one is switched on for them.
     *
     * @return array{driver: string, api_key: string, models: array<string, string>}|null
     */
    public function agentCredentials(): ?array
    {
        foreach ($this->factory->system('captainai_vendors')->where(['enabled' => 1, 'voice_agents' => 1]) as $row) {
            if (!$this->supports((string) $row['driver'], 'voice_agents')) {
                continue;
            }
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            if ($key !== '') {
                return ['driver' => strtolower((string) $row['driver']), 'api_key' => $key, 'models' => self::agentModels($row)];
            }
        }

        return null;
    }

    /** @return list<array{driver: string, api_key: string}> vendors whose own usage report can be read */
    public function checkable(): array
    {
        $out = [];
        foreach ($this->factory->system('captainai_vendors')->where(['enabled' => 1, 'driver' => 'deepgram']) as $row) {
            $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');
            if ($key !== '') {
                $out[] = ['driver' => 'deepgram', 'api_key' => $key];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null price row for agent minutes, which are not priced like transcription */
    public function agentPrices(string $driver): ?array
    {
        $row = $this->findRowByDriver($driver);

        return $row === null ? null : ['price_minute_micros' => $row['price_agent_minute_micros'] ?? null, 'currency' => $row['currency'] ?? ''];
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
     * @param array<string, mixed> $row
     * @return array{listen: string, think_provider: string, think: string}
     */
    private static function agentModels(array $row): array
    {
        return [
            'listen' => (string) ($row['agent_listen_model'] ?? '') ?: 'nova-3',
            'think_provider' => (string) ($row['agent_think_provider'] ?? '') ?: 'open_ai',
            'think' => (string) ($row['agent_think_model'] ?? '') ?: 'gpt-4o-mini',
        ];
    }

    /**
     * Models used by voice agents. Empty goes back to the default.
     *
     * @param array<string, mixed> $payload
     * @return array<string, ?string>
     */
    private static function models(array $payload): array
    {
        $in = $payload['agent_models'] ?? null;
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        foreach (['listen' => 'agent_listen_model', 'think_provider' => 'agent_think_provider', 'think' => 'agent_think_model'] as $k => $column) {
            $v = trim(is_scalar($in[$k] ?? null) ? (string) $in[$k] : '');
            if (preg_match($k === 'think_provider' ? '/^(open_ai|anthropic|google|)$/' : '/^[A-Za-z0-9._:-]{0,64}$/', $v) !== 1) {
                throw new RuntimeException('Use a model name without spaces, or leave it empty');
            }
            $out[$column] = $v !== '' ? $v : null;
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    public function driverForRow(array $row): AiSttDriver
    {
        $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');

        return $this->drivers->make((string) ($row['driver'] ?? ''), $key);
    }

    /**
     * Prices used to estimate cost. Empty clears a price.
     *
     * @param array<string, mixed> $payload
     * @return array<string, int|string|null>
     */
    private static function prices(array $payload): array
    {
        $out = [];
        foreach (['price_minute' => 'price_minute_micros', 'price_kchar' => 'price_kchar_micros', 'price_agent_minute' => 'price_agent_minute_micros'] as $in => $column) {
            if (!array_key_exists($in, $payload)) {
                continue;
            }
            $v = $payload[$in];
            if ($v === null || $v === '') {
                $out[$column] = null;
                continue;
            }
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > 1000) {
                throw new RuntimeException('Use a price from 0 to 1000, or leave it empty');
            }
            $out[$column] = (int) round((float) $v * 1000000);
        }
        if (array_key_exists('currency', $payload)) {
            $c = strtoupper(trim((string) $payload['currency']));
            if ($c !== '' && preg_match('/^[A-Z]{3}$/', $c) !== 1) {
                throw new RuntimeException('Use a three-letter currency code, for example USD');
            }
            $out['currency'] = $c !== '' ? $c : null;
        }

        return $out;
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

    private function clearDefaults(): void
    {
        foreach ($this->factory->system('captainai_vendors')->all() as $row) {
            if (!empty($row['is_default'])) {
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
            'price_minute' => isset($row['price_minute_micros']) ? (int) $row['price_minute_micros'] / 1000000 : null,
            'price_kchar' => isset($row['price_kchar_micros']) ? (int) $row['price_kchar_micros'] / 1000000 : null,
            'price_agent_minute' => isset($row['price_agent_minute_micros']) ? (int) $row['price_agent_minute_micros'] / 1000000 : null,
            'voice_agents' => !empty($row['voice_agents']),
            'agent_models' => self::agentModels($row),
            'currency' => (string) ($row['currency'] ?? ''),
            'has_api_key' => trim((string) ($row['config_enc'] ?? '')) !== '',
        ];
    }
}
