<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Appliance IPv4 + hostname. PHP writes desired state; the system agent applies ifupdown.
 */
final class NetworkService
{
    public function __construct(
        private readonly SystemAgent $agent,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.read');

        return $this->snapshot();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.write');
        $spec = $this->normalize($payload);
        $desired = $this->readDesired();
        $ifaces = [];
        foreach ($desired['interfaces'] as $row) {
            if (($row['name'] ?? '') !== $spec['name']) {
                $ifaces[] = $row;
            }
        }
        $ifaces[] = $spec;
        $hostname = array_key_exists('hostname', $payload)
            ? $this->normalizeHostname((string) $payload['hostname'])
            : (string) ($desired['hostname'] ?? '');
        $next = [
            'hostname' => $hostname,
            'interfaces' => $ifaces,
        ];
        $this->writeDesired($next);

        $apply = [
            'queued' => false,
            'applied' => false,
            'message' => 'Test environment does not change host networking.',
        ];
        $hostnameApply = [
            'queued' => false,
            'applied' => false,
            'message' => 'Test environment does not change the hostname.',
        ];
        if ($this->environment !== 'test') {
            if ($hostname !== '') {
                $hostResult = $this->agent->call('hostname.set', ['name' => $hostname]);
                $hostnameApply = [
                    'queued' => false,
                    'applied' => $hostResult->ok,
                    'message' => $hostResult->ok
                        ? $hostResult->message
                        : (string) ($hostResult->error ?? 'Hostname apply failed'),
                ];
            }
            $args = [
                'iface' => $spec['name'],
                'method' => $spec['method'],
            ];
            if ($spec['method'] === 'static') {
                $args['address'] = (string) $spec['address'];
                $args['prefix'] = (string) $spec['prefix'];
                $args['gateway'] = (string) ($spec['gateway'] ?? '');
                $args['dns'] = implode(' ', $spec['dns']);
                $args['search'] = (string) ($spec['search'] ?? '');
            }
            $result = $this->agent->call('network.apply', $args);
            $apply = [
                'queued' => false,
                'applied' => $result->ok,
                'message' => $result->ok
                    ? $result->message
                    : (string) ($result->error ?? 'Network apply failed'),
            ];
        }

        $out = $this->snapshot();
        $out['apply'] = $apply;
        $out['hostname_apply'] = $hostnameApply;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $desired = $this->readDesired();
        $status = $this->agent->call('network.status');
        $live = $status->ok ? $status->data : [];

        return [
            'hostname' => (string) ($live['hostname'] ?? ($desired['hostname'] ?: gethostname())),
            'interfaces' => is_array($live['interfaces'] ?? null) ? $live['interfaces'] : [],
            'dns' => is_array($live['dns'] ?? null) ? $live['dns'] : [],
            'search' => (string) ($live['search'] ?? ''),
            'desired' => $desired,
            'agent' => $this->agentStatus($status->ok ? null : $status),
        ];
    }

    /**
     * @return array{available: bool, ok: bool, message: string}
     */
    private function agentStatus(?SystemAgentResult $failed = null): array
    {
        $available = $this->agent->available();
        if (!$available) {
            return [
                'available' => false,
                'ok' => false,
                'message' => 'system-agent socket is not available',
            ];
        }
        if ($failed !== null) {
            return [
                'available' => true,
                'ok' => false,
                'message' => (string) ($failed->error ?? 'network.status failed'),
            ];
        }

        return [
            'available' => true,
            'ok' => true,
            'message' => 'status',
        ];
    }

    /**
     * @return array{hostname: string, interfaces: list<array<string, mixed>>}
     */
    private function readDesired(): array
    {
        $path = $this->desiredPath();
        if (!@is_file($path)) {
            return ['hostname' => '', 'interfaces' => []];
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['hostname' => '', 'interfaces' => []];
        }
        if (!is_array($decoded)) {
            return ['hostname' => '', 'interfaces' => []];
        }
        $ifaces = [];
        foreach ($decoded['interfaces'] ?? [] as $row) {
            if (is_array($row) && isset($row['name'])) {
                $ifaces[] = $row;
            }
        }

        return [
            'hostname' => is_string($decoded['hostname'] ?? null) ? (string) $decoded['hostname'] : '',
            'interfaces' => $ifaces,
        ];
    }

    /**
     * @param array{hostname: string, interfaces: list<array<string, mixed>>} $payload
     */
    private function writeDesired(array $payload): void
    {
        $path = $this->desiredPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        @chmod($path, 0644);
    }

    private function desiredPath(): string
    {
        if ($this->environment === 'test') {
            return sys_get_temp_dir() . '/captain-captainsystem-network-test.json';
        }

        return $this->paths->systemDesiredFile('network.json');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalize(array $payload): array
    {
        $name = trim((string) ($payload['iface'] ?? $payload['name'] ?? ''));
        if ($name === '' || preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,14}$/', $name) !== 1 || $name === 'lo') {
            throw new ValidationException(['iface' => ['invalid']]);
        }
        $method = strtolower(trim((string) ($payload['method'] ?? '')));
        if (!in_array($method, ['dhcp', 'static'], true)) {
            throw new ValidationException(['method' => ['invalid']]);
        }
        $spec = [
            'name' => $name,
            'method' => $method,
        ];
        if ($method === 'dhcp') {
            return $spec;
        }
        $address = trim((string) ($payload['address'] ?? ''));
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new ValidationException(['address' => ['invalid']]);
        }
        $prefix = (int) ($payload['prefix'] ?? 24);
        if ($prefix < 1 || $prefix > 32) {
            throw new ValidationException(['prefix' => ['invalid']]);
        }
        $gateway = trim((string) ($payload['gateway'] ?? ''));
        if ($gateway === '') {
            throw new ValidationException(['gateway' => ['required']]);
        }
        if (filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new ValidationException(['gateway' => ['invalid']]);
        }
        if (!$this->ipv4OnSubnet($gateway, $address, $prefix) || $gateway === $address) {
            throw new ValidationException(['gateway' => ['not_on_subnet']]);
        }
        $dnsRaw = $payload['dns'] ?? [];
        if (is_string($dnsRaw)) {
            $dnsRaw = preg_split('/[\s,]+/', $dnsRaw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($dnsRaw)) {
            throw new ValidationException(['dns' => ['invalid']]);
        }
        $dns = [];
        foreach ($dnsRaw as $server) {
            $server = trim((string) $server);
            if ($server === '') {
                continue;
            }
            if (filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new ValidationException(['dns' => ['invalid']]);
            }
            if (!in_array($server, $dns, true)) {
                $dns[] = $server;
            }
        }
        if ($dns === [] || count($dns) > 3) {
            throw new ValidationException(['dns' => ['invalid']]);
        }
        $search = trim((string) ($payload['search'] ?? ''));
        if ($search !== '' && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $search) !== 1) {
            throw new ValidationException(['search' => ['invalid']]);
        }

        return [
            'name' => $name,
            'method' => 'static',
            'address' => $address,
            'prefix' => $prefix,
            'gateway' => $gateway,
            'dns' => $dns,
            'search' => $search,
        ];
    }

    private function normalizeHostname(string $hostname): string
    {
        $hostname = trim($hostname);
        if ($hostname === '') {
            return '';
        }
        if (in_array(strtolower($hostname), ['localhost', 'localhost.localdomain'], true)) {
            throw new ValidationException(['hostname' => ['invalid']]);
        }
        if (preg_match(
            '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/',
            $hostname,
        ) !== 1 || strlen($hostname) > 253) {
            throw new ValidationException(['hostname' => ['invalid']]);
        }

        return $hostname;
    }

    private function ipv4OnSubnet(string $ip, string $address, int $prefix): bool
    {
        $ipLong = ip2long($ip);
        $addrLong = ip2long($address);
        if ($ipLong === false || $addrLong === false) {
            return false;
        }
        $ipLong = $ipLong & 0xFFFFFFFF;
        $addrLong = $addrLong & 0xFFFFFFFF;
        $mask = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
        if (($ipLong & $mask) !== ($addrLong & $mask)) {
            return false;
        }
        if ($prefix <= 30) {
            $network = $addrLong & $mask;
            $broadcast = $network | ((~$mask) & 0xFFFFFFFF);

            return $ipLong !== $network && $ipLong !== $broadcast;
        }

        return true;
    }
}
