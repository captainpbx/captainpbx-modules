<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Media\RecordingRef;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\SecretBox;

final class RecordingsCloud
{
    private const PROVIDERS = ['none', 's3', 's3_compatible'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /** @return array<string, mixed> */
    public function publicSettings(TenantContext $ctx): array
    {
        $row = $this->row($ctx);
        $enabled = !empty($row['enabled']);
        $hasSecret = (string) ($row['secret_enc'] ?? '') !== '';
        $access = trim((string) ($row['access_key'] ?? ''));
        $status = 'idle';
        if ($enabled) {
            $status = $hasSecret && $access !== '' ? 'ready' : 'needs_credentials';
        }

        return [
            'enabled' => $enabled,
            'provider' => (string) ($row['provider'] ?? 'none'),
            'endpoint' => $row['endpoint'] ?? null,
            'bucket' => $row['bucket'] ?? null,
            'prefix' => $row['prefix'] ?? null,
            'region' => $row['region'] ?? null,
            'notes' => $row['notes'] ?? null,
            'keep_local' => !array_key_exists('keep_local', $row) || !empty($row['keep_local']),
            'access_key' => $access !== '' ? $access : null,
            'has_secret' => $hasSecret,
            'sync_status' => $status,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(TenantContext $ctx, array $payload): array
    {
        $existing = $this->row($ctx);
        $provider = strtolower(trim((string) ($payload['provider'] ?? $existing['provider'] ?? 'none')));
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new ValidationException(['provider' => ['invalid']]);
        }
        $enabled = !empty($payload['enabled'] ?? $existing['enabled'] ?? 0);
        if (!$enabled) {
            $provider = 'none';
        } elseif ($provider === 'none') {
            $provider = 's3_compatible';
        }
        $secretEnc = $existing['secret_enc'] ?? null;
        if (array_key_exists('secret', $payload)) {
            $plain = (string) $payload['secret'];
            $secretEnc = $plain !== '' ? $this->secrets->encrypt($plain) : null;
        }
        $fields = [
            'enabled' => $enabled ? 1 : 0,
            'provider' => $provider,
            'endpoint' => $this->nullable($payload['endpoint'] ?? $existing['endpoint'] ?? null),
            'bucket' => $this->nullable($payload['bucket'] ?? $existing['bucket'] ?? null),
            'prefix' => $this->nullable($payload['prefix'] ?? $existing['prefix'] ?? null),
            'region' => $this->nullable($payload['region'] ?? $existing['region'] ?? null),
            'notes' => $this->nullable($payload['notes'] ?? $existing['notes'] ?? null),
            'access_key' => $this->nullable($payload['access_key'] ?? $existing['access_key'] ?? null),
            'secret_enc' => $secretEnc,
            'keep_local' => !empty($payload['keep_local'] ?? $existing['keep_local'] ?? 1) ? 1 : 0,
        ];
        $rows = $this->factory->tenant('recordings_cloud_settings', $ctx)->all();
        if ($rows === []) {
            $this->factory->tenant('recordings_cloud_settings', $ctx)->insert($fields);
        } else {
            $this->factory->tenant('recordings_cloud_settings', $ctx)->update((string) $rows[0]['id'], $fields);
        }

        return $this->publicSettings($ctx);
    }

    public function syncTenant(TenantContext $ctx): int
    {
        $cfg = $this->publicSettings($ctx);
        if (empty($cfg['enabled']) || ($cfg['sync_status'] ?? '') !== 'ready') {
            return 0;
        }
        $creds = $this->creds($ctx);
        if ($creds === null) {
            return 0;
        }
        $keep = !empty($cfg['keep_local']);
        $n = 0;
        foreach ($this->factory->tenant('recordings_items', $ctx)->where(['status' => 'ready']) as $row) {
            $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
            if ($rel === '') {
                continue;
            }
            $full = $this->paths->recordingsDir($ctx->tenantId()) . '/' . $rel;
            if (!is_file($full)) {
                continue;
            }
            $key = $this->objectKey($cfg, $ctx->tenantId(), $rel);
            $body = (string) file_get_contents($full);
            $ok = $this->s3($creds, 'PUT', $this->objectUrl($cfg, $key), $body, 'audio/wav');
            if (!$ok) {
                continue;
            }
            $patch = [
                'cloud_key' => $key,
                'location' => $keep ? 'local_and_cloud' : 'cloud',
            ];
            if (!$keep) {
                @unlink($full);
            }
            $this->factory->tenant('recordings_items', $ctx)->update((string) $row['id'], $patch);
            $n++;
        }

        return $n;
    }

    public function downloadToTemp(TenantContext $ctx, RecordingRef $ref): ?string
    {
        $key = $ref->cloudKey;
        if ($key === null || $key === '') {
            return null;
        }
        $cfg = $this->publicSettings($ctx);
        $creds = $this->creds($ctx);
        if ($creds === null) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'captain-rec-cloud-');
        if ($tmp === false) {
            return null;
        }
        $body = $this->s3Body($creds, 'GET', $this->objectUrl($cfg, $key));
        if ($body === null) {
            @unlink($tmp);

            return null;
        }
        file_put_contents($tmp, $body);

        return $tmp;
    }

    /** @param array<string, mixed> $row */
    public function deleteObject(TenantContext $ctx, array $row): void
    {
        $key = trim((string) ($row['cloud_key'] ?? ''));
        if ($key === '') {
            return;
        }
        $cfg = $this->publicSettings($ctx);
        $creds = $this->creds($ctx);
        if ($creds === null) {
            return;
        }
        $this->s3($creds, 'DELETE', $this->objectUrl($cfg, $key), '', '');
    }

    /** @return array<string, mixed> */
    private function row(TenantContext $ctx): array
    {
        $rows = $this->factory->tenant('recordings_cloud_settings', $ctx)->all();

        return $rows[0] ?? [
            'enabled' => 0,
            'provider' => 'none',
            'endpoint' => null,
            'bucket' => null,
            'prefix' => null,
            'region' => null,
            'notes' => null,
            'access_key' => null,
            'secret_enc' => null,
            'keep_local' => 1,
        ];
    }

    /** @return array{access: string, secret: string, region: string, cfg: array<string, mixed>}|null */
    private function creds(TenantContext $ctx): ?array
    {
        $row = $this->row($ctx);
        $access = trim((string) ($row['access_key'] ?? ''));
        $enc = (string) ($row['secret_enc'] ?? '');
        if ($access === '' || $enc === '') {
            return null;
        }
        try {
            $secret = $this->secrets->decrypt($enc);
        } catch (\Throwable) {
            return null;
        }
        $region = trim((string) ($row['region'] ?? ''));
        if ($region === '') {
            $region = 'us-east-1';
        }

        return [
            'access' => $access,
            'secret' => $secret,
            'region' => $region,
            'cfg' => $this->publicSettings($ctx),
        ];
    }

    /** @param array<string, mixed> $cfg */
    private function objectKey(array $cfg, string $tenantId, string $rel): string
    {
        $prefix = trim((string) ($cfg['prefix'] ?? ''), '/');
        $path = 'tenants/' . $tenantId . '/recordings/' . ltrim($rel, '/');

        return $prefix !== '' ? $prefix . '/' . $path : $path;
    }

    /** @param array<string, mixed> $cfg */
    private function objectUrl(array $cfg, string $key): string
    {
        $bucket = trim((string) ($cfg['bucket'] ?? ''));
        $endpoint = rtrim(trim((string) ($cfg['endpoint'] ?? '')), '/');
        $enc = implode('/', array_map('rawurlencode', explode('/', $key)));
        if ($endpoint !== '') {
            return $endpoint . '/' . rawurlencode($bucket) . '/' . $enc;
        }
        $region = trim((string) ($cfg['region'] ?? 'us-east-1'));
        $host = $bucket . '.s3.' . $region . '.amazonaws.com';

        return 'https://' . $host . '/' . $enc;
    }

    /**
     * @param array{access: string, secret: string, region: string, cfg: array<string, mixed>} $creds
     */
    private function s3(array $creds, string $method, string $url, string $body, string $contentType): bool
    {
        return $this->s3Body($creds, $method, $url, $body, $contentType) !== null || $method === 'DELETE';
    }

    /**
     * @param array{access: string, secret: string, region: string, cfg: array<string, mixed>} $creds
     */
    private function s3Body(array $creds, string $method, string $url, string $body = '', string $contentType = ''): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
            return null;
        }
        $host = (string) $parts['host'];
        $path = (string) $parts['path'];
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $payloadHash = hash('sha256', $body);
        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if ($contentType !== '' && ($method === 'PUT' || $method === 'POST')) {
            $headers['content-type'] = $contentType;
        }
        ksort($headers);
        $signed = implode(';', array_keys($headers));
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $canonical = $method . "\n" . $path . "\n\n" . $canonicalHeaders . "\n" . $signed . "\n" . $payloadHash;
        $scope = $date . '/' . $creds['region'] . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $creds['secret'], true);
        $kRegion = hash_hmac('sha256', $creds['region'], $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . $creds['access'] . '/' . $scope
            . ', SignedHeaders=' . $signed . ', Signature=' . $signature;
        $curlHeaders = ['Authorization: ' . $auth];
        foreach ($headers as $name => $value) {
            if ($name === 'host') {
                continue;
            }
            $curlHeaders[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($method === 'PUT' || $method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($raw) || $code < 200 || $code >= 300) {
            return $method === 'DELETE' && ($code === 204 || $code === 404) ? '' : null;
        }

        return $raw;
    }

    private function nullable(mixed $value): ?string
    {
        $s = trim((string) ($value ?? ''));

        return $s !== '' ? $s : null;
    }
}
