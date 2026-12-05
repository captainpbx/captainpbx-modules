<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

/** One text-to-speech request to the vendor. */
class SpeechVendorClient
{
    private const ENDPOINT = 'https://api.deepgram.com/v1/speak';

    /**
     * @return array{ok: bool, audio: string, http: int, error: string, request_id: ?string, maybe_billed: bool}
     */
    public function speak(string $apiKey, string $model, string $text): array
    {
        $query = http_build_query(['model' => $model, 'encoding' => 'linear16', 'sample_rate' => 8000, 'container' => 'wav']);
        $ch = curl_init(self::ENDPOINT . '?' . $query);
        if ($ch === false) {
            return ['ok' => false, 'audio' => '', 'http' => 0, 'error' => 'curl init failed', 'request_id' => null, 'maybe_billed' => false];
        }
        $requestId = null;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Token ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['text' => $text], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$requestId): int {
                if (stripos($line, 'dg-request-id:') === 0) {
                    $requestId = trim(substr($line, 14));
                }

                return strlen($line);
            },
        ]);
        $audio = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sent = (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD) > 0;
        $error = curl_error($ch);
        curl_close($ch);
        $audio = is_string($audio) ? $audio : '';
        $http2xx = $code >= 200 && $code < 300;

        return [
            'ok' => $http2xx && $error === '' && strlen($audio) >= 64 && str_starts_with($audio, 'RIFF'),
            'audio' => $audio,
            'http' => $code,
            'error' => $error !== '' ? $error : ($http2xx ? '' : substr($audio, 0, 300)),
            'request_id' => $requestId,
            // Sent but the answer was lost or unusable: the vendor may still charge for it.
            'maybe_billed' => $http2xx || ($code === 0 && $sent),
        ];
    }
}
