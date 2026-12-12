<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\SpeechUsageSource;

/**
 * Text-to-speech through the default Captain AI vendor, or the first one that can speak when the default
 * only transcribes. The same key does speech-to-text and text-to-speech.
 *
 * Output is 8 kHz, 16-bit mono WAV, which Asterisk plays without transcoding.
 */
final class CaptainAiSpeech implements SpeechSynthesizer, SpeechUsageSource
{
    /** Text longer than this is refused rather than billed by surprise. */
    private const MAX_CHARS = 1800;

    /** Account voices are read again after this long. */
    private const VOICE_TTL = 21600;

    /** Last good list, used while the vendor cannot be reached. */
    private const VOICE_KEEP = 2592000;

    /** Voices of the vendor that has no fixed list come from its account. */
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
        private readonly ?CaptainAiRedis $redis = null,
    ) {
    }

    /** @var array<string, list<array{id: string, label: string, language: string, gender?: string}>> */
    private array $accountVoices = [];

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
        if ($this->vendors->speechCredentials() === null) {
            return false;
        }

        return $this->policy->tenantEntitled($tenantId);
    }

    public function voices(): array
    {
        $creds = $this->vendors->speechCredentials();
        if ($creds === null || $creds['driver'] === 'deepgram') {
            return self::VOICES;
        }

        return $this->accountVoicesOf($creds['driver'], $creds['api_key']);
    }

    /**
     * A saved voice another vendor owns (or one since removed) becomes a voice of the same language,
     * then the first one.
     *
     * @param list<array{id: string, label: string, language: string, gender?: string}> $voices
     */
    public static function pickVoice(array $voices, string $wanted): ?string
    {
        if ($voices === []) {
            return null;
        }
        $ids = array_column($voices, 'id');
        if ($wanted !== '' && in_array($wanted, $ids, true)) {
            return $wanted;
        }
        if (preg_match('/-([a-z]{2})$/', $wanted, $m) === 1) {
            foreach ($voices as $v) {
                if (($v['language'] ?? '') === $m[1]) {
                    return (string) $v['id'];
                }
            }
        }

        return (string) $ids[0];
    }

    /** @return list<array{id: string, label: string, language: string, gender?: string}> */
    private function accountVoicesOf(string $driver, string $apiKey): array
    {
        $key = 'captainai:voices:' . $driver . ':' . substr(hash('sha256', $apiKey), 0, 16);
        if (isset($this->accountVoices[$key])) {
            return $this->accountVoices[$key];
        }
        $cached = $this->redis?->cacheGet($key);
        $list = is_string($cached) ? json_decode($cached, true) : null;
        if (!is_array($list)) {
            $list = $this->client->accountVoices($apiKey, $driver);
            if ($list !== null) {
                $json = json_encode($list, JSON_THROW_ON_ERROR);
                $this->redis?->cacheSet($key, $json, self::VOICE_TTL);
                $this->redis?->cacheSet($key . ':last', $json, self::VOICE_KEEP);
            } else {
                $this->log->warning('captainai', 'speech', 'Voice list could not be read from the vendor', ['driver' => $driver]);
                $last = $this->redis?->cacheGet($key . ':last');
                $list = is_string($last) ? json_decode($last, true) : null;
            }
        }
        $list = is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
        $this->accountVoices[$key] = $list;

        return $list;
    }

    public function synthesize(string $tenantId, string $text, string $voice, string $destPath): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_CHARS || !$this->available($tenantId)) {
            return false;
        }
        $creds = $this->vendors->speechCredentials();
        if ($creds === null) {
            return false;
        }
        $picked = self::pickVoice($creds['driver'] === 'deepgram' ? self::VOICES : $this->accountVoicesOf($creds['driver'], $creds['api_key']), $voice);
        if ($picked === null) {
            $this->log->warning('captainai', 'speech', 'Text-to-speech has no voice to use', ['tenant_id' => $tenantId, 'driver' => $creds['driver']]);

            return false;
        }
        $voice = $picked;
        $r = $this->client->speak($creds['api_key'], $voice, $text, $creds['driver']);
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
