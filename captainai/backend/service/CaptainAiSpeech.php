<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;

/**
 * Text-to-speech through the default Captain AI vendor. Deepgram keys work for both speech-to-text
 * and text-to-speech (Aura voices), so no second credential is needed.
 *
 * Output is requested as 8 kHz, 16-bit mono WAV, which Asterisk plays without transcoding.
 */
final class CaptainAiSpeech implements SpeechSynthesizer
{
    private const ENDPOINT = 'https://api.deepgram.com/v1/speak';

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
    ) {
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
        $query = http_build_query([
            'model' => $voice,
            'encoding' => 'linear16',
            'sample_rate' => 8000,
            'container' => 'wav',
        ]);
        $ch = curl_init(self::ENDPOINT . '?' . $query);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . $creds['api_key'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode(['text' => $text], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ]);
        $audio = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if (!is_string($audio) || $code < 200 || $code >= 300 || strlen($audio) < 64 || !str_starts_with($audio, 'RIFF')) {
            $this->log->warning('captainai', 'speech', 'Text-to-speech failed', [
                'tenant_id' => $tenantId,
                'voice' => $voice,
                'http' => $code,
                'error' => $err !== '' ? $err : (is_string($audio) ? substr($audio, 0, 300) : ''),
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
