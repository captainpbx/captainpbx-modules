<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/** Plain HTTP for vendor classes. No vendor knowledge here. */
class VendorHttp
{
    /**
     * Posts JSON and returns the raw answer, for audio.
     *
     * @param list<string> $headers
     * @param array<string, mixed> $body
     * @return array{ok: bool, body: string, http: int, error: string, request_id: ?string, sent: bool}
     */
    public function post(string $url, array $headers, array $body, int $timeout = 60): array
    {
        return $this->send('POST', $url, $headers, $body, $timeout);
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed>|null $body
     * @return array{ok: bool, body: string, http: int, error: string, request_id: ?string, sent: bool}
     */
    public function send(string $method, string $url, array $headers, ?array $body, int $timeout = 60): array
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
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => 'curl init failed', 'request_id' => null, 'sent' => false];
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [...$headers, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HEADERFUNCTION => $headerFn,
        ]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sent = (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD) > 0;
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'ok' => $code >= 200 && $code < 300 && $error === '',
            'body' => is_string($out) ? $out : '',
            'http' => $code,
            'error' => $error,
            'request_id' => $requestId !== '' ? $requestId : null,
            'sent' => $sent,
        ];
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: string} status, decoded JSON (empty when not JSON), raw body
     */
    public function getJson(string $url, array $headers, int $timeout = 15): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, [], ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [...$headers, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $body = is_string($body) ? $body : '';
        $data = json_decode($body, true);

        return [$code, is_array($data) ? $data : [], $body];
    }

    /**
     * The common answer of SpeaksText::speak from one post.
     *
     * @param array{ok: bool, body: string, http: int, error: string, request_id: ?string, sent: bool} $r
     * @return array{ok: bool, audio: string, http: int, error: string, request_id: ?string, maybe_billed: bool}
     */
    public static function speech(array $r, string $audio): array
    {
        $http2xx = $r['http'] >= 200 && $r['http'] < 300;

        return [
            'ok' => $r['ok'] && strlen($audio) >= 64 && str_starts_with($audio, 'RIFF'),
            'audio' => $audio,
            'http' => $r['http'],
            'error' => $r['error'] !== '' ? $r['error'] : ($http2xx ? '' : substr($r['body'], 0, 300)),
            'request_id' => $r['request_id'],
            // Sent but the answer was lost or unusable: the vendor may still charge for it.
            'maybe_billed' => $http2xx || ($r['http'] === 0 && $r['sent']),
        ];
    }

    /** "ok", "no_access" or "error" from an HTTP status. */
    public static function keyStatus(int $code): string
    {
        return $code === 200 ? 'ok' : (in_array($code, [401, 403], true) ? 'no_access' : 'error');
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
}
