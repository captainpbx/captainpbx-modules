<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

/**
 * Posts one event to an app, signed the standard way: headers webhook-id, webhook-timestamp and
 * webhook-signature ("v1,<base64 HMAC-SHA256 of id.timestamp.body>"). During a secret change both
 * signatures are sent, so the receiver can switch over in either order.
 */
class WebhookSender
{
    public const TIMEOUT_MS = 5000;

    /**
     * @param array<string, mixed> $event
     * @return array{ok: bool, http_code: int, latency_ms: int, error: string, body: string}
     */
    public function send(string $url, string $secret, array $event, ?string $previousSecret = null, int $timeoutMs = self::TIMEOUT_MS): array
    {
        $body = (string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $id = (string) ($event['id'] ?? '');
        $ts = (string) time();
        $sigs = [self::sign($secret, $id, $ts, $body)];
        if ($previousSecret !== null && $previousSecret !== '') {
            $sigs[] = self::sign($previousSecret, $id, $ts, $body);
        }
        $start = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeoutMs),
            CURLOPT_TIMEOUT_MS => max(500, $timeoutMs),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'User-Agent: CaptainPBX-Connect/1',
                'webhook-id: ' . $id,
                'webhook-timestamp: ' . $ts,
                'webhook-signature: ' . implode(' ', $sigs),
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ms = (int) round((microtime(true) - $start) * 1000);
        $ok = $code >= 200 && $code < 300;

        return [
            'ok' => $ok,
            'http_code' => $code,
            'latency_ms' => $ms,
            'error' => $ok ? '' : ($err !== '' ? mb_substr($err, 0, 200) : 'HTTP ' . $code),
            'body' => is_string($resp) ? mb_substr($resp, 0, 2000) : '',
        ];
    }

    public static function sign(string $secret, string $id, string $timestamp, string $body): string
    {
        $key = str_starts_with($secret, 'whsec_') ? (string) base64_decode(substr($secret, 6), true) : $secret;

        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
    }
}
