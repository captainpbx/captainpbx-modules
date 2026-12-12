<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

/** One text-to-speech request to the vendor, and the voices it offers. */
class SpeechVendorClient
{
    private const DEEPGRAM = 'https://api.deepgram.com/v1/speak';

    private const ELEVENLABS = 'https://api.elevenlabs.io/v1/text-to-speech/';

    private const ELEVENLABS_VOICES = 'https://api.elevenlabs.io/v2/voices';

    /** Fast, cheap and speaks every language the vendor supports. */
    public const ELEVENLABS_MODEL = 'eleven_flash_v2_5';

    /**
     * @return array{ok: bool, audio: string, http: int, error: string, request_id: ?string, maybe_billed: bool}
     */
    public function speak(string $apiKey, string $voice, string $text, string $driver = 'deepgram'): array
    {
        $requestId = null;
        $headerFn = static function ($c, string $line) use (&$requestId): int {
            foreach (['dg-request-id:', 'request-id:'] as $name) {
                if (stripos($line, $name) === 0) {
                    $requestId = trim(substr($line, strlen($name)));
                }
            }

            return strlen($line);
        };
        if ($driver === 'elevenlabs') {
            // Raw 16-bit PCM at 8 kHz; the WAV header is added below.
            $url = self::ELEVENLABS . rawurlencode($voice) . '?' . http_build_query(['output_format' => 'pcm_8000']);
            $headers = ['xi-api-key: ' . $apiKey, 'Content-Type: application/json'];
            $body = ['text' => $text, 'model_id' => self::ELEVENLABS_MODEL];
        } else {
            $url = self::DEEPGRAM . '?' . http_build_query(['model' => $voice, 'encoding' => 'linear16', 'sample_rate' => 8000, 'container' => 'wav']);
            $headers = ['Authorization: Token ' . $apiKey, 'Content-Type: application/json'];
            $body = ['text' => $text];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'audio' => '', 'http' => 0, 'error' => 'curl init failed', 'request_id' => null, 'maybe_billed' => false];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => $headerFn,
        ]);
        $audio = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sent = (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD) > 0;
        $error = curl_error($ch);
        curl_close($ch);
        $audio = is_string($audio) ? $audio : '';
        $http2xx = $code >= 200 && $code < 300;
        if ($driver === 'elevenlabs' && $http2xx && $audio !== '' && !str_starts_with($audio, 'RIFF')) {
            $audio = self::wav8k($audio);
        }

        return [
            'ok' => $http2xx && $error === '' && strlen($audio) >= 64 && str_starts_with($audio, 'RIFF'),
            'audio' => $audio,
            'http' => $code,
            'error' => $error !== '' ? $error : ($http2xx ? '' : substr($audio, 0, 300)),
            'request_id' => $requestId !== '' ? $requestId : null,
            // Sent but the answer was lost or unusable: the vendor may still charge for it.
            'maybe_billed' => $http2xx || ($code === 0 && $sent),
        ];
    }

    /** 16-bit mono PCM at 8 kHz wrapped as a WAV file. */
    public static function wav8k(string $pcm): string
    {
        if (strlen($pcm) % 2 === 1) {
            $pcm = substr($pcm, 0, -1);
        }

        return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
            . 'data' . pack('V', strlen($pcm)) . $pcm;
    }

    /**
     * Voices on the vendor account. Null when the vendor could not be reached.
     *
     * @return list<array{id: string, label: string, language: string, gender?: string}>|null
     */
    public function accountVoices(string $apiKey, string $driver): ?array
    {
        if ($driver !== 'elevenlabs') {
            return null;
        }
        $out = [];
        $token = null;
        for ($page = 0; $page < 5; $page++) {
            $query = ['page_size' => 100] + ($token !== null ? ['next_page_token' => $token] : []);
            $ch = curl_init(self::ELEVENLABS_VOICES . '?' . http_build_query($query));
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => ['xi-api-key: ' . $apiKey, 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!is_string($resp) || $code !== 200) {
                return $page === 0 ? null : $out;
            }
            $json = json_decode($resp, true);
            if (!is_array($json)) {
                return $page === 0 ? null : $out;
            }
            $out = [...$out, ...self::elevenLabsVoices($json)];
            $token = is_string($json['next_page_token'] ?? null) && !empty($json['has_more']) ? $json['next_page_token'] : null;
            if ($token === null) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $json one page of the voices list
     * @return list<array{id: string, label: string, language: string, gender?: string}>
     */
    public static function elevenLabsVoices(array $json): array
    {
        $out = [];
        foreach (is_array($json['voices'] ?? null) ? $json['voices'] : [] as $v) {
            if (!is_array($v)) {
                continue;
            }
            $id = (string) ($v['voice_id'] ?? '');
            $name = trim((string) ($v['name'] ?? ''));
            if (preg_match('/^[A-Za-z0-9]{8,64}$/', $id) !== 1 || $name === '') {
                continue;
            }
            $labels = is_array($v['labels'] ?? null) ? $v['labels'] : [];
            $lang = strtolower(substr((string) ($labels['language'] ?? ''), 0, 2));
            $extra = array_values(array_filter([
                ucfirst(trim((string) ($labels['accent'] ?? ''))),
                trim((string) ($labels['descriptive'] ?? $labels['description'] ?? '')),
            ], static fn (string $s): bool => $s !== ''));
            $voice = [
                'id' => $id,
                'label' => $extra !== [] ? $name . ' (' . implode(', ', $extra) . ')' : $name,
                // The model speaks the language of the text with any voice.
                'language' => preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : 'en',
            ];
            $gender = strtolower((string) ($labels['gender'] ?? ''));
            if (in_array($gender, ['female', 'male'], true)) {
                $voice['gender'] = $gender;
            }
            $out[] = $voice;
        }

        return $out;
    }
}
