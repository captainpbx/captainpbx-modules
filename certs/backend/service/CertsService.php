<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Certs\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentAvailabilityAlert;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Platform TLS inventory. PHP never shell_exec or edits nginx; System Agent owns PEMs.
 */
final class CertsService
{
    private const TABLE = 'certs_certificates';
    private const DEPLOYMENTS = 'certs_deployments';
    private const LIVE_CRT = '/etc/ssl/captainpbx/captainpbx.crt';
    private const LIVE_KEY = '/etc/ssl/captainpbx/captainpbx.key';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SystemAgent $agent,
        private readonly SystemAgentAvailabilityAlert $agentAlert,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /**
     * @return array{certificates: list<array<string, mixed>>, active: array<string, mixed>, agent: array{available: bool}}
     */
    public function inventory(): array
    {
        $this->auth('certs.read');
        try {
            $this->agentAlert->sync();
        } catch (\Throwable) {
            // Inventory must still load if the platform alert cannot be written.
        }
        $this->syncFromDisk();
        $rows = $this->factory->system(self::TABLE)->all();
        $certs = array_map(fn (array $r): array => $this->publicRow($r), $rows);
        usort($certs, static function (array $a, array $b): int {
            if (($a['is_default_https'] ?? false) !== ($b['is_default_https'] ?? false)) {
                return ($a['is_default_https'] ?? false) ? -1 : 1;
            }

            return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });
        $active = null;
        foreach ($certs as $c) {
            if (!empty($c['is_default_https'])) {
                $active = $c;
                break;
            }
        }
        if ($active === null && $certs !== []) {
            $active = $certs[0];
        }

        return [
            'certificates' => $certs,
            'active' => $this->activeSummary($active),
            'agent' => ['available' => $this->environment === 'test' || $this->agent->available()],
            'hostname_hint' => $this->hostnameHint(),
            'acme' => [
                'challenge' => 'http-01',
                'providers' => self::acmeProviders(),
                'dns01_available' => false,
            ],
        ];
    }

    /**
     * @return list<array{id: string, label: string, directory: string, description: string}>
     */
    public static function acmeProviders(): array
    {
        return [
            [
                'id' => 'letsencrypt',
                'label' => 'Let’s Encrypt',
                'directory' => 'https://acme-v02.api.letsencrypt.org/directory',
                'description' => 'Default free public ACME CA. Requires a public FQDN with port 80 reachable for HTTP-01.',
            ],
            [
                'id' => 'letsencrypt-staging',
                'label' => 'Let’s Encrypt (staging)',
                'directory' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
                'description' => 'Test endpoint — certificates are not trusted by browsers. Use to verify ACME before production.',
            ],
            [
                'id' => 'custom',
                'label' => 'Custom ACME directory',
                'directory' => '',
                'description' => 'Any ACME v2 directory URL (https://…). Same protocol as Let’s Encrypt; different certificate authority.',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function issueAcme(array $payload): array
    {
        $this->auth('certs.write');
        $domains = $this->normalizeAcmeDomains($payload['domains'] ?? $payload['sans'] ?? null);
        $email = trim((string) ($payload['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException(['email' => ['email']]);
        }
        $provider = strtolower(trim((string) ($payload['provider'] ?? 'letsencrypt')));
        $directory = trim((string) ($payload['directory'] ?? $payload['directory_url'] ?? ''));
        if ($provider === 'custom' && $directory === '') {
            throw new ValidationException(['directory' => ['required']]);
        }
        if ($directory !== '' && !str_starts_with($directory, 'https://')) {
            throw new ValidationException(['directory' => ['https']]);
        }
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            $name = 'ACME ' . $domains[0];
        }
        $setDefault = $this->truthy($payload['set_default'] ?? true);
        $autoRenew = $this->truthy($payload['auto_renew'] ?? true);
        $id = Ulid::generate();

        $meta = [
            'primary_name' => $domains[0],
            'sans' => $domains,
            'fingerprint_sha256' => 'test-acme-' . substr(hash('sha256', implode(',', $domains)), 0, 32),
            'not_before' => gmdate('Y-m-d\TH:i:s\Z'),
            'not_after' => gmdate('Y-m-d\TH:i:s\Z', time() + 90 * 86400),
        ];

        if ($this->environment !== 'test') {
            $this->agent->call('certs.nginx.acme_webroot', []);
            $args = [
                'cert_id' => $id,
                'domains' => implode(',', $domains),
                'email' => $email,
                'provider' => $provider,
                'set_default' => $setDefault ? '1' : '0',
            ];
            if ($directory !== '') {
                $args['directory'] = $directory;
            }
            $result = $this->agent->call('certs.acme.issue', $args);
            if (!$result->ok) {
                throw new ValidationException(['domains' => [(string) ($result->error ?? 'ACME issue failed')]]);
            }
            $meta = $this->mergeAgentMeta($meta, $result->data);
        }

        if ($setDefault) {
            $this->clearDefaultHttps();
        }
        $this->factory->system(self::TABLE)->insert([
            'id' => $id,
            'name' => $name,
            'primary_name' => (string) ($meta['primary_name'] ?? $domains[0]),
            'sans_json' => json_encode($meta['sans'] ?? $domains, JSON_THROW_ON_ERROR),
            'source' => 'acme',
            'challenge' => 'http-01',
            'acme_provider' => $provider === 'custom' ? 'custom' : $provider,
            'dns_provider' => null,
            'not_before' => $meta['not_before'] ?? null,
            'not_after' => $meta['not_after'] ?? null,
            'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? null,
            'status' => $setDefault ? 'deployed' : 'issued',
            'last_error' => null,
            'auto_renew' => $autoRenew ? '1' : '0',
            'is_default_https' => $setDefault ? '1' : '0',
        ]);
        if ($setDefault) {
            $this->recordDeploy($id, true);
        }
        $row = $this->factory->system(self::TABLE)->find($id);
        if ($row === null) {
            throw new NotFoundException('certificate');
        }

        return $this->publicRow($row);
    }

    /**
     * @return array{renewed: int, skipped: int, errors: list<string>}
     */
    public function renewDueAuthorized(): array
    {
        $this->auth('certs.write');

        return $this->renewDue();
    }

    /**
     * Renew ACME certificates that are due (≤30 days) and have auto_renew enabled.
     * Used by the platform job (no session) and by renewDueAuthorized().
     *
     * @return array{renewed: int, skipped: int, errors: list<string>}
     */
    public function renewDue(): array
    {
        $renewed = 0;
        $skipped = 0;
        $errors = [];
        foreach ($this->factory->system(self::TABLE)->all() as $row) {
            if ((string) ($row['source'] ?? '') !== 'acme') {
                continue;
            }
            if (!$this->flag($row['auto_renew'] ?? '0')) {
                ++$skipped;
                continue;
            }
            $days = null;
            $notAfter = isset($row['not_after']) && is_string($row['not_after']) ? $row['not_after'] : null;
            if ($notAfter) {
                try {
                    $end = new DateTimeImmutable($notAfter);
                    $days = (int) floor(($end->getTimestamp() - time()) / 86400);
                } catch (\Exception) {
                    $days = null;
                }
            }
            if ($days !== null && $days > 30) {
                ++$skipped;
                continue;
            }
            $id = (string) $row['id'];
            $sans = [];
            $decoded = json_decode((string) ($row['sans_json'] ?? '[]'), true);
            if (is_array($decoded)) {
                $sans = array_values(array_filter($decoded, static fn ($v): bool => is_string($v) && $v !== ''));
            }
            if ($sans === []) {
                $sans = [(string) ($row['primary_name'] ?? '')];
            }
            $provider = (string) ($row['acme_provider'] ?? 'letsencrypt');
            if ($this->environment === 'test') {
                $this->factory->system(self::TABLE)->update($id, [
                    'not_after' => gmdate('Y-m-d\TH:i:s\Z', time() + 90 * 86400),
                    'status' => 'deployed',
                    'last_error' => null,
                ]);
                ++$renewed;
                continue;
            }
            $result = $this->agent->call('certs.acme.renew', [
                'cert_id' => $id,
                'domains' => implode(',', $sans),
                'provider' => $provider,
                'email' => '',
                'set_default' => $this->flag($row['is_default_https'] ?? '0') ? '1' : '0',
            ]);
            if (!$result->ok) {
                $msg = (string) ($result->error ?? 'renew failed');
                $errors[] = $id . ': ' . $msg;
                $this->factory->system(self::TABLE)->update($id, [
                    'status' => 'error',
                    'last_error' => $msg,
                ]);
                continue;
            }
            $meta = $this->mergeAgentMeta([
                'primary_name' => null,
                'sans' => [],
                'not_before' => null,
                'not_after' => null,
                'fingerprint_sha256' => null,
            ], $result->data);
            $this->factory->system(self::TABLE)->update($id, [
                'primary_name' => (string) ($meta['primary_name'] ?? $row['primary_name']),
                'sans_json' => json_encode($meta['sans'] ?: $sans, JSON_THROW_ON_ERROR),
                'not_before' => $meta['not_before'] ?? $row['not_before'],
                'not_after' => $meta['not_after'] ?? $row['not_after'],
                'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? $row['fingerprint_sha256'],
                'status' => 'deployed',
                'last_error' => null,
            ]);
            ++$renewed;
        }

        return ['renewed' => $renewed, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function normalizeAcmeDomains(mixed $raw): array
    {
        $list = [];
        if (is_string($raw) && $raw !== '') {
            $list = array_map('trim', explode(',', $raw));
        } elseif (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $list[] = trim($item);
                }
            }
        }
        if ($list === []) {
            throw new ValidationException(['domains' => ['required']]);
        }
        $out = [];
        foreach ($list as $name) {
            $name = strtolower($name);
            if (str_starts_with($name, '*.')) {
                throw new ValidationException(['domains' => ['wildcard']]);
            }
            $out[] = $this->normalizeName($name, 'domains');
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array<string, mixed>
     */
    public function ensureSelfSigned(): array
    {
        $this->auth('certs.write');
        $this->syncFromDisk();
        $existing = $this->findSelfSigned();
        if ($existing !== null) {
            if (!$this->flag($existing['is_default_https'] ?? '0')) {
                return $this->deploy((string) $existing['id']);
            }

            return $this->publicRow($existing);
        }
        $cn = $this->hostnameHint() ?? 'localhost';
        $sans = $this->defaultSans($cn);

        return $this->issueSelfSigned($cn, $sans, regenerate: false);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function regenerateSelfSigned(array $payload): array
    {
        $this->auth('certs.write');
        $cn = trim((string) ($payload['common_name'] ?? ''));
        if ($cn === '') {
            $cn = $this->hostnameHint() ?? 'localhost';
        }
        $cn = $this->normalizeName($cn, 'common_name');
        $sans = $this->normalizeSans($payload['sans'] ?? null, $cn);

        return $this->issueSelfSigned($cn, $sans, regenerate: true);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function importPems(array $payload): array
    {
        $this->auth('certs.write');
        $certPem = trim((string) ($payload['certificate'] ?? $payload['cert_pem'] ?? ''));
        $keyPem = trim((string) ($payload['private_key'] ?? $payload['key_pem'] ?? ''));
        $chainPem = trim((string) ($payload['chain'] ?? $payload['chain_pem'] ?? ''));
        $name = trim((string) ($payload['name'] ?? 'Uploaded certificate'));
        $setDefault = $this->truthy($payload['set_default'] ?? $payload['make_active'] ?? true);

        if ($certPem === '' || !str_contains($certPem, 'BEGIN CERTIFICATE')) {
            throw new ValidationException(['certificate' => ['pem_required']]);
        }
        if ($keyPem === '' || !str_contains($keyPem, 'PRIVATE KEY')) {
            throw new ValidationException(['private_key' => ['pem_required']]);
        }
        if (!function_exists('openssl_x509_check_private_key') || !openssl_x509_check_private_key($certPem, $keyPem)) {
            throw new ValidationException(['private_key' => ['mismatch']]);
        }

        $fullchain = $certPem;
        if ($chainPem !== '') {
            $fullchain = rtrim($certPem) . "\n" . ltrim($chainPem) . "\n";
        }
        $meta = $this->parsePemMeta($certPem);
        $id = Ulid::generate();
        $now = $this->nowIso();

        if ($this->environment !== 'test') {
            $this->writeStaging($id, $fullchain, $keyPem);
            $result = $this->agent->call('certs.import', [
                'cert_id' => $id,
                'set_default' => $setDefault ? '1' : '0',
            ]);
            if (!$result->ok) {
                throw new ValidationException(['certificate' => [(string) ($result->error ?? 'Import failed')]]);
            }
            $meta = $this->mergeAgentMeta($meta, $result->data);
        }

        if ($setDefault) {
            $this->clearDefaultHttps();
        }
        $this->factory->system(self::TABLE)->insert([
            'id' => $id,
            'name' => $name !== '' ? $name : (string) ($meta['primary_name'] ?? 'Uploaded'),
            'primary_name' => (string) ($meta['primary_name'] ?? 'unknown'),
            'sans_json' => json_encode($meta['sans'] ?? [], JSON_THROW_ON_ERROR),
            'source' => 'uploaded',
            'challenge' => 'none',
            'acme_provider' => null,
            'dns_provider' => null,
            'not_before' => $meta['not_before'] ?? null,
            'not_after' => $meta['not_after'] ?? null,
            'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? null,
            'status' => $setDefault ? 'deployed' : 'issued',
            'last_error' => null,
            'auto_renew' => '0',
            'is_default_https' => $setDefault ? '1' : '0',
        ]);
        if ($setDefault) {
            $this->recordDeploy($id, true);
        }

        $row = $this->factory->system(self::TABLE)->find($id);
        if ($row === null) {
            throw new NotFoundException('certificate');
        }

        return $this->publicRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function deploy(string $id): array
    {
        $this->auth('certs.write');
        Ulid::assertValid($id);
        $row = $this->factory->system(self::TABLE)->find($id);
        if ($row === null) {
            throw new NotFoundException('certificate');
        }

        if ($this->environment !== 'test') {
            $result = $this->agent->call('certs.deploy', ['cert_id' => $id]);
            if (!$result->ok) {
                throw new ValidationException(['id' => [(string) ($result->error ?? 'Deploy failed')]]);
            }
        }

        $this->clearDefaultHttps();
        $this->factory->system(self::TABLE)->update($id, [
            'is_default_https' => '1',
            'status' => 'deployed',
            'last_error' => null,
        ]);
        $this->recordDeploy($id, true);
        $updated = $this->factory->system(self::TABLE)->find($id);

        return $this->publicRow($updated ?? $row);
    }

    /**
     * @return array<string, mixed>
     */
    public function rollbackToSelfSigned(): array
    {
        $this->auth('certs.write');
        $self = $this->findSelfSigned();
        if ($self === null) {
            return $this->ensureSelfSigned();
        }

        return $this->deploy((string) $self['id']);
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }

    /**
     * @param list<string> $sans
     * @return array<string, mixed>
     */
    private function issueSelfSigned(string $cn, array $sans, bool $regenerate): array
    {
        $existing = $this->findSelfSigned();
        $id = $existing !== null ? (string) $existing['id'] : Ulid::generate();
        $verb = $regenerate || $existing === null ? 'certs.selfsigned.regenerate' : 'certs.selfsigned.ensure';
        $meta = [
            'primary_name' => $cn,
            'sans' => $sans,
            'fingerprint_sha256' => 'test-' . substr(hash('sha256', $cn . implode(',', $sans)), 0, 40),
            'not_before' => gmdate('Y-m-d\TH:i:s\Z'),
            'not_after' => gmdate('Y-m-d\TH:i:s\Z', time() + 3650 * 86400),
        ];

        if ($this->environment !== 'test') {
            $result = $this->agent->call($verb, [
                'cert_id' => $id,
                'common_name' => $cn,
                'sans' => implode(',', $sans),
            ]);
            if (!$result->ok) {
                throw new ValidationException(['common_name' => [(string) ($result->error ?? 'Self-signed failed')]]);
            }
            $meta = $this->mergeAgentMeta($meta, $result->data);
            if (isset($result->data['cert_id']) && is_string($result->data['cert_id']) && $result->data['cert_id'] !== '') {
                $id = (string) $result->data['cert_id'];
            }
        }

        $this->clearDefaultHttps();
        $fields = [
            'name' => 'Self-signed',
            'primary_name' => (string) ($meta['primary_name'] ?? $cn),
            'sans_json' => json_encode($meta['sans'] ?? $sans, JSON_THROW_ON_ERROR),
            'source' => 'self_signed',
            'challenge' => 'none',
            'acme_provider' => null,
            'dns_provider' => null,
            'not_before' => $meta['not_before'] ?? null,
            'not_after' => $meta['not_after'] ?? null,
            'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? null,
            'status' => 'deployed',
            'last_error' => null,
            'auto_renew' => '0',
            'is_default_https' => '1',
        ];

        if ($existing !== null && (string) $existing['id'] === $id) {
            $this->factory->system(self::TABLE)->update($id, $fields);
        } else {
            $fields['id'] = $id;
            $this->factory->system(self::TABLE)->insert($fields);
        }
        $this->recordDeploy($id, true);
        $row = $this->factory->system(self::TABLE)->find($id);
        if ($row === null) {
            throw new NotFoundException('certificate');
        }

        return $this->publicRow($row);
    }

    private function syncFromDisk(): void
    {
        if ($this->environment === 'test') {
            return;
        }
        // PHP open_basedir excludes /etc/ssl/captainpbx - never probe that path from FPM.
        if ($this->factory->system(self::TABLE)->all() !== []) {
            return;
        }
        if (!$this->agent->available()) {
            $this->syncFromManagedStore();

            return;
        }

        $inspect = $this->agent->call('certs.inspect', ['path' => self::LIVE_CRT]);
        if (!$inspect->ok) {
            $this->syncFromManagedStore();

            return;
        }

        $id = Ulid::generate();
        $meta = $this->mergeAgentMeta([
            'primary_name' => null,
            'sans' => [],
            'not_before' => null,
            'not_after' => null,
            'fingerprint_sha256' => null,
        ], $inspect->data);

        $adopt = $this->agent->call('certs.import', [
            'cert_id' => $id,
            'set_default' => '1',
            'adopt_live' => '1',
        ]);
        if (!$adopt->ok) {
            // Inventory can still list the live leaf from inspect metadata.
            $meta = $this->mergeAgentMeta($meta, $adopt->data);
        } else {
            $meta = $this->mergeAgentMeta($meta, $adopt->data);
        }

        $this->factory->system(self::TABLE)->insert([
            'id' => $id,
            'name' => 'Self-signed (appliance)',
            'primary_name' => (string) ($meta['primary_name'] ?? 'localhost'),
            'sans_json' => json_encode($meta['sans'] ?? [], JSON_THROW_ON_ERROR),
            'source' => 'self_signed',
            'challenge' => 'none',
            'acme_provider' => null,
            'dns_provider' => null,
            'not_before' => $meta['not_before'] ?? null,
            'not_after' => $meta['not_after'] ?? null,
            'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? null,
            'status' => 'deployed',
            'last_error' => null,
            'auto_renew' => '0',
            'is_default_https' => '1',
        ]);
        $this->recordDeploy($id, true);
    }

    /**
     * Adopt the newest managed PEM under CAPTAIN_DATADIR/certs (open_basedir-safe).
     */
    private function syncFromManagedStore(): void
    {
        $root = $this->certsRoot();
        if (!@is_dir($root)) {
            return;
        }
        $bestPem = null;
        $bestId = null;
        $bestMtime = 0;
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'staging') {
                continue;
            }
            $pem = $root . '/' . $entry . '/fullchain.pem';
            if (!@is_readable($pem)) {
                continue;
            }
            $mtime = (int) @filemtime($pem);
            if ($mtime >= $bestMtime) {
                $bestMtime = $mtime;
                $bestPem = $pem;
                $bestId = $entry;
            }
        }
        if ($bestPem === null || $bestId === null || !Ulid::isValid($bestId)) {
            return;
        }
        $pem = (string) @file_get_contents($bestPem);
        if ($pem === '' || !str_contains($pem, 'BEGIN CERTIFICATE')) {
            return;
        }
        $meta = $this->parsePemMeta($pem);
        $this->factory->system(self::TABLE)->insert([
            'id' => $bestId,
            'name' => 'Self-signed (appliance)',
            'primary_name' => (string) ($meta['primary_name'] ?? 'localhost'),
            'sans_json' => json_encode($meta['sans'] ?? [], JSON_THROW_ON_ERROR),
            'source' => 'self_signed',
            'challenge' => 'none',
            'acme_provider' => null,
            'dns_provider' => null,
            'not_before' => $meta['not_before'] ?? null,
            'not_after' => $meta['not_after'] ?? null,
            'fingerprint_sha256' => $meta['fingerprint_sha256'] ?? null,
            'status' => 'deployed',
            'last_error' => null,
            'auto_renew' => '0',
            'is_default_https' => '1',
        ]);
        $this->recordDeploy($bestId, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSelfSigned(): ?array
    {
        foreach ($this->factory->system(self::TABLE)->all() as $row) {
            if ((string) ($row['source'] ?? '') === 'self_signed') {
                return $row;
            }
        }

        return null;
    }

    private function clearDefaultHttps(): void
    {
        foreach ($this->factory->system(self::TABLE)->all() as $row) {
            if ($this->flag($row['is_default_https'] ?? '0')) {
                $this->factory->system(self::TABLE)->update((string) $row['id'], ['is_default_https' => '0']);
            }
        }
    }

    private function recordDeploy(string $certId, bool $ok): void
    {
        $now = $this->nowIso();
        $existing = null;
        foreach ($this->factory->system(self::DEPLOYMENTS)->all() as $row) {
            if ((string) ($row['certificate_id'] ?? '') === $certId
                && (string) ($row['consumer'] ?? '') === 'nginx_https') {
                $existing = $row;
                break;
            }
        }
        $fields = [
            'certificate_id' => $certId,
            'consumer' => 'nginx_https',
            'deployed_at' => $now,
            'reload_ok' => $ok ? '1' : '0',
        ];
        if ($existing !== null) {
            $this->factory->system(self::DEPLOYMENTS)->update((string) $existing['id'], $fields);
        } else {
            $this->factory->system(self::DEPLOYMENTS)->insert($fields);
        }
    }

    /**
     * @param array<string, mixed>|null $active
     * @return array<string, mixed>
     */
    private function activeSummary(?array $active): array
    {
        if ($active === null) {
            return [
                'source' => null,
                'name' => null,
                'primary_name' => null,
                'not_after' => null,
                'days_left' => null,
                'warn' => false,
            ];
        }
        $days = $active['days_left'] ?? null;

        return [
            'id' => $active['id'] ?? null,
            'source' => $active['source'] ?? null,
            'name' => $active['name'] ?? null,
            'primary_name' => $active['primary_name'] ?? null,
            'not_after' => $active['not_after'] ?? null,
            'days_left' => $days,
            'warn' => is_int($days) && $days < 30,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $sans = [];
        $raw = $row['sans_json'] ?? '[]';
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $sans = array_values(array_filter($decoded, static fn ($v): bool => is_string($v) && $v !== ''));
            }
        }
        $notAfter = isset($row['not_after']) && is_string($row['not_after']) ? $row['not_after'] : null;
        $daysLeft = null;
        if ($notAfter !== null && $notAfter !== '') {
            try {
                $end = new DateTimeImmutable($notAfter);
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $daysLeft = (int) floor(($end->getTimestamp() - $now->getTimestamp()) / 86400);
            } catch (\Exception) {
                $daysLeft = null;
            }
        }

        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'primary_name' => (string) ($row['primary_name'] ?? ''),
            'sans' => $sans,
            'source' => (string) ($row['source'] ?? ''),
            'challenge' => (string) ($row['challenge'] ?? 'none'),
            'not_before' => $row['not_before'] ?? null,
            'not_after' => $notAfter,
            'fingerprint_sha256' => $row['fingerprint_sha256'] ?? null,
            'status' => (string) ($row['status'] ?? ''),
            'last_error' => $row['last_error'] ?? null,
            'auto_renew' => $this->flag($row['auto_renew'] ?? '0'),
            'acme_provider' => $row['acme_provider'] ?? null,
            'is_default_https' => $this->flag($row['is_default_https'] ?? '0'),
            'days_left' => $daysLeft,
        ];
    }

    /**
     * @return array{primary_name: ?string, sans: list<string>, not_before: ?string, not_after: ?string, fingerprint_sha256: ?string}
     */
    private function parsePemMeta(string $pem): array
    {
        $out = [
            'primary_name' => null,
            'sans' => [],
            'not_before' => null,
            'not_after' => null,
            'fingerprint_sha256' => null,
        ];
        if (!function_exists('openssl_x509_parse')) {
            return $out;
        }
        $parsed = @openssl_x509_parse($pem);
        if (!is_array($parsed)) {
            return $out;
        }
        $cn = $parsed['subject']['CN'] ?? null;
        if (is_string($cn) && $cn !== '') {
            $out['primary_name'] = $cn;
        }
        $sans = [];
        $alt = $parsed['extensions']['subjectAltName'] ?? '';
        if (is_string($alt) && $alt !== '') {
            foreach (explode(',', $alt) as $part) {
                $part = trim($part);
                if (str_starts_with($part, 'DNS:')) {
                    $sans[] = substr($part, 4);
                } elseif (str_starts_with($part, 'IP Address:')) {
                    $sans[] = substr($part, 11);
                } elseif (str_starts_with($part, 'IP:')) {
                    $sans[] = substr($part, 3);
                }
            }
        }
        $out['sans'] = array_values(array_unique($sans));
        if (isset($parsed['validFrom_time_t'])) {
            $out['not_before'] = gmdate('Y-m-d\TH:i:s\Z', (int) $parsed['validFrom_time_t']);
        }
        if (isset($parsed['validTo_time_t'])) {
            $out['not_after'] = gmdate('Y-m-d\TH:i:s\Z', (int) $parsed['validTo_time_t']);
        }
        $res = @openssl_x509_read($pem);
        if ($res !== false) {
            $der = '';
            if (@openssl_x509_export($res, $der, false)) {
                // fingerprint of DER is awkward; use sha256 of PEM body via openssl_x509_fingerprint when available
            }
            if (function_exists('openssl_x509_fingerprint')) {
                $fp = @openssl_x509_fingerprint($res, 'sha256');
                if (is_string($fp) && $fp !== '') {
                    $out['fingerprint_sha256'] = strtoupper($fp);
                }
            }
        }

        return $out;
    }

    /**
     * @param array{primary_name: ?string, sans: list<string>, not_before: ?string, not_after: ?string, fingerprint_sha256: ?string} $base
     * @param array<string, mixed> $data
     * @return array{primary_name: ?string, sans: list<string>, not_before: ?string, not_after: ?string, fingerprint_sha256: ?string}
     */
    private function mergeAgentMeta(array $base, array $data): array
    {
        if (isset($data['primary_name']) && is_string($data['primary_name']) && $data['primary_name'] !== '') {
            $base['primary_name'] = $data['primary_name'];
        }
        if (isset($data['fingerprint_sha256']) && is_string($data['fingerprint_sha256'])) {
            $base['fingerprint_sha256'] = $data['fingerprint_sha256'];
        }
        if (isset($data['not_before']) && is_string($data['not_before'])) {
            $base['not_before'] = $data['not_before'];
        }
        if (isset($data['not_after']) && is_string($data['not_after'])) {
            $base['not_after'] = $data['not_after'];
        }
        if (isset($data['sans']) && is_array($data['sans'])) {
            $base['sans'] = array_values(array_filter($data['sans'], static fn ($v): bool => is_string($v) && $v !== ''));
        } elseif (isset($data['sans']) && is_string($data['sans']) && $data['sans'] !== '') {
            $base['sans'] = array_values(array_filter(array_map('trim', explode(',', $data['sans']))));
        }

        return $base;
    }

    private function writeStaging(string $id, string $fullchain, string $key): void
    {
        $dir = $this->certsRoot() . '/staging/' . $id;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new ValidationException(['certificate' => ['staging_dir']]);
        }
        if (@file_put_contents($dir . '/fullchain.pem', $fullchain) === false
            || @file_put_contents($dir . '/privkey.pem', $key) === false) {
            throw new ValidationException(['certificate' => ['staging_write']]);
        }
        @chmod($dir . '/fullchain.pem', 0640);
        @chmod($dir . '/privkey.pem', 0640);
    }

    private function hostnameHint(): ?string
    {
        $desired = $this->paths->systemDesiredFile('network.json');
        if (!@is_readable($desired)) {
            $host = gethostname();

            return is_string($host) && $host !== '' && $host !== '(none)' ? $host : null;
        }
        $raw = (string) @file_get_contents($desired);
        $json = json_decode($raw, true);
        if (is_array($json) && isset($json['hostname']) && is_string($json['hostname']) && $json['hostname'] !== '') {
            return $json['hostname'];
        }
        $host = gethostname();

        return is_string($host) && $host !== '' ? $host : null;
    }

    /**
     * @return list<string>
     */
    private function defaultSans(string $cn): array
    {
        $sans = [$cn];
        if ($cn !== 'localhost') {
            $sans[] = 'localhost';
        }
        $sans[] = '127.0.0.1';

        return array_values(array_unique($sans));
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private function normalizeSans(mixed $raw, string $cn): array
    {
        $list = [];
        if (is_string($raw) && $raw !== '') {
            $list = array_map('trim', explode(',', $raw));
        } elseif (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $list[] = trim($item);
                }
            }
        }
        if ($list === []) {
            return $this->defaultSans($cn);
        }
        $out = [];
        foreach ($list as $name) {
            $out[] = $this->normalizeName($name, 'sans');
        }
        if (!in_array($cn, $out, true)) {
            array_unshift($out, $cn);
        }

        return array_values(array_unique($out));
    }

    private function normalizeName(string $name, string $field): string
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 253) {
            throw new ValidationException([$field => ['hostname']]);
        }
        if (filter_var($name, FILTER_VALIDATE_IP)) {
            return $name;
        }
        if (!preg_match('/^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(?:\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))*$/', $name)
            && $name !== 'localhost') {
            throw new ValidationException([$field => ['hostname']]);
        }

        return $name;
    }

    private function flag(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1';
    }

    private function truthy(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v === 1;
        }
        if (is_string($v)) {
            return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $v;
    }

    private function certsRoot(): string
    {
        return $this->paths->dataRoot() . '/certs';
    }

    private function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
