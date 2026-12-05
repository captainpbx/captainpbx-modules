<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\SpeechUsageSource;

/**
 * Text-to-speech through the default Captain AI vendor. Deepgram keys work for both speech-to-text
 * and text-to-speech (Aura voices), so no second credential is needed.
 *
 * Output is requested as 8 kHz, 16-bit mono WAV, which Asterisk plays without transcoding.
 */
final class CaptainAiSpeech implements SpeechSynthesizer, SpeechUsageSource
{
    /** Text longer than this is refused rather than billed by surprise. */
    private const MAX_CHARS = 1800;

    private const VOICES = [
        ['id' => 'aura-2-thalia-en', 'label' => 'Thalia (English, warm)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-andromeda-en', 'label' => 'Andromeda (English, calm)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-helena-en', 'label' => 'Helena (English, friendly)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-asteria-en', 'label' => 'Asteria (English, clear)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-apollo-en', 'label' => 'Apollo (English, confident)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-arcas-en', 'label' => 'Arcas (English, natural)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-aries-en', 'label' => 'Aries (English, steady)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-celeste-es', 'label' => 'Celeste (Spanish)', 'language' => 'es', 'gender' => 'female'],
        ['id' => 'aura-2-estrella-es', 'label' => 'Estrella (Spanish)', 'language' => 'es', 'gender' => 'female'],
        ['id' => 'aura-2-nestor-es', 'label' => 'Nestor (Spanish)', 'language' => 'es', 'gender' => 'male'],
    ];

    public function __construct(
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiPolicy $policy,
        private readonly AppLogger $log,
        private readonly CaptainAiUsageService $usage,
        private readonly SpeechVendorClient $client,
    ) {
    }

    /** @var array{module: string, type: string, id: string} */
    private array $source = ['module' => '', 'type' => '', 'id' => ''];

    public function forSource(string $module, string $type, string $id): SpeechSynthesizer
    {
        $copy = clone $this;
        $copy->source = ['module' => $module, 'type' => $type, 'id' => $id];

        return $copy;
    }

    public function available(string $tenantId): bool
    {
        $creds = $this->vendors->defaultCredentials();
        if ($creds === null || $creds['driver'] !== 'deepgram') {
            return false;
        }

        return $this->policy->tenantEntitled($tenantId);
    }

    public function voices(): array
    {
        return self::VOICES;
    }

    public function synthesize(string $tenantId, string $text, string $voice, string $destPath): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_CHARS || !$this->available($tenantId)) {
            return false;
        }
        $creds = $this->vendors->defaultCredentials();
        if ($creds === null) {
            return false;
        }
        if (!in_array($voice, array_column(self::VOICES, 'id'), true)) {
            $voice = self::VOICES[0]['id'];
        }
        $r = $this->client->speak($creds['api_key'], $voice, $text);
        try {
            $this->usage->record($tenantId, [
                'request_key' => 'tts:' . Ulid::generate(),
                'feature' => 'speech',
                'unit' => 'characters',
                'quantity' => $r['ok'] || $r['maybe_billed'] ? mb_strlen($text) : 0,
                'estimated' => !$r['ok'] && $r['maybe_billed'],
                'result' => $r['ok'] ? 'success' : ($r['maybe_billed'] ? 'unknown' : 'failed'),
                'vendor' => $creds['driver'],
                'model' => $voice,
                'vendor_request_id' => $r['request_id'],
                'vendor_row' => $creds['row'],
                'source_module' => $this->source['module'],
                'source_type' => $this->source['type'],
                'source_id' => $this->source['id'],
            ]);
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'usage', 'Speech usage was not saved', [
                'tenant_id' => $tenantId,
                'vendor_request_id' => $r['request_id'],
                'characters' => mb_strlen($text),
                'error' => $e->getMessage(),
            ]);
        }
        $audio = $r['audio'];
        if (!$r['ok']) {
            $this->log->warning('captainai', 'speech', 'Text-to-speech failed', [
                'tenant_id' => $tenantId,
                'voice' => $voice,
                'http' => $r['http'],
                'error' => $r['error'],
            ]);

            return false;
        }
        $dir = dirname($destPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $destPath . '.part';
        if (file_put_contents($tmp, $audio) === false) {
            return false;
        }

        return rename($tmp, $destPath);
    }
}
