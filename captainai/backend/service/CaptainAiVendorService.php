<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Transcription\DeepgramDriver;
use RuntimeException;

final class CaptainAiVendorService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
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
                'default_model' => 'nova-3',
                'models' => ['nova-3', 'nova-2', 'nova-2-phonecall'],
            ],
            [
                'driver' => 'elevenlabs',
                'name' => 'ElevenLabs',
                'blurb' => 'Speech-to-text and voice AI. Coming in a later Captain AI release.',
                'available' => false,
                'default_model' => '',
                'models' => [],
            ],
            [
                'driver' => 'openai',
                'name' => 'OpenAI Whisper',
                'blurb' => 'Whisper-class transcription via API. Coming in a later Captain AI release.',
                'available' => false,
                'default_model' => '',
                'models' => [],
            ],
            [
                'driver' => 'google',
                'name' => 'Google Speech-to-Text',
                'blurb' => 'Cloud Speech-to-Text. Coming in a later Captain AI release.',
                'available' => false,
                'default_model' => '',
                'models' => [],
            ],
            [
                'driver' => 'amazon',
                'name' => 'Amazon Transcribe',
                'blurb' => 'AWS Transcribe. Coming in a later Captain AI release.',
                'available' => false,
                'default_model' => '',
                'models' => [],
            ],
        ];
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
        if ($driver !== 'deepgram') {
            throw new RuntimeException('Unsupported driver (v1 supports deepgram)');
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
            'label' => trim((string) ($payload['label'] ?? 'Deepgram')) ?: 'Deepgram',
            'enabled' => !isset($payload['enabled']) || !empty($payload['enabled']) ? 1 : 0,
            'config_enc' => $this->secrets->encrypt(json_encode(['api_key' => $apiKey], JSON_THROW_ON_ERROR)),
            'model' => trim((string) ($payload['model'] ?? 'nova-3')) ?: 'nova-3',
            'language' => trim((string) ($payload['language'] ?? 'en')) ?: 'en',
            'diarize' => 1,
            'is_default' => $isDefault ? 1 : 0,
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
        $patch = [];
        foreach (['label', 'model', 'language'] as $k) {
            if (array_key_exists($k, $payload)) {
                $patch[$k] = trim((string) $payload[$k]);
            }
        }
        if (array_key_exists('enabled', $payload)) {
            $patch['enabled'] = !empty($payload['enabled']) ? 1 : 0;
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
     * @return array{driver: string, api_key: string}|null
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

        return ['driver' => strtolower((string) ($row['driver'] ?? '')), 'api_key' => $key];
    }

    /** @param array<string, mixed> $row */
    public function driverForRow(array $row): AiSttDriver
    {
        $key = (string) ($this->decryptConfig($row)['api_key'] ?? '');

        return match ((string) ($row['driver'] ?? '')) {
            'deepgram' => new DeepgramDriver($key),
            default => throw new RuntimeException('Unsupported driver'),
        };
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
            'model' => (string) ($row['model'] ?? 'nova-3'),
            'language' => (string) ($row['language'] ?? 'en'),
            'diarize' => !empty($row['diarize']),
            'is_default' => !empty($row['is_default']),
            'has_api_key' => trim((string) ($row['config_enc'] ?? '')) !== '',
        ];
    }
}
