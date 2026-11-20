<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Storage\ConnectivityProbe;
use CaptainPbx\CaptainCore\Storage\ObjectStorage;
use CaptainPbx\CaptainCore\Storage\ObjectStorageFactory;

final class VaultDestinationService
{
    private const DRIVERS = ['local', 's3_compatible', 'sftp'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
        private readonly ObjectStorageFactory $storageFactory,
        private readonly ConnectivityProbe $probe,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $out = [];
        foreach ($this->factory->system('vault_destinations')->all() as $row) {
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $row = $this->factory->system('vault_destinations')->find($id);
        if ($row === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }

        return $this->publicRow($row);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $fields = $this->normalize($payload, null);
        $id = $this->factory->system('vault_destinations')->insert($fields);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $existing = $this->factory->system('vault_destinations')->find($id);
        if ($existing === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }
        $fields = $this->normalize($payload, $existing);
        $this->factory->system('vault_destinations')->update($id, $fields);

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $this->factory->system('vault_destinations')->delete($id);
    }

    /** @return array<string, mixed> */
    public function test(string $id): array
    {
        $storage = $this->storageFor($id);
        $result = $this->probe->test($storage);
        $this->factory->system('vault_destinations')->update($id, [
            'last_test_ok' => $result['ok'] ? '1' : '0',
            'last_test_at' => gmdate('c'),
            'last_test_error' => $result['error'],
        ]);

        return $result;
    }

    public function storageFor(string $id): ObjectStorage
    {
        $row = $this->factory->system('vault_destinations')->find($id);
        if ($row === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }
        $config = json_decode((string) ($row['config_json'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config)) {
            $config = [];
        }
        $driver = (string) ($row['driver'] ?? 'local');
        $secret = '';
        if (!empty($row['secret_enc'])) {
            try {
                $secret = $this->secrets->decrypt((string) $row['secret_enc']);
            } catch (\Throwable) {
                $secret = '';
            }
        }
        if ($driver === 'local' && empty($config['root'])) {
            $config['root'] = $this->paths->dataRoot() . '/vault/local';
        }
        if ($driver === 's3_compatible' || $driver === 's3') {
            $config['secret'] = $secret;
        }
        if ($driver === 'sftp') {
            $authMode = strtolower((string) ($config['auth_mode'] ?? 'password'));
            if ($authMode === 'key') {
                // Encrypted secret: raw PEM, or JSON {private_key, passphrase}.
                if ($secret !== '') {
                    $decoded = json_decode($secret, true);
                    if (is_array($decoded) && isset($decoded['private_key'])) {
                        $config['private_key'] = (string) $decoded['private_key'];
                        $config['key_passphrase'] = (string) ($decoded['passphrase'] ?? '');
                    } else {
                        $config['private_key'] = $secret;
                    }
                }
                $config['password'] = '';
            } else {
                $config['password'] = $secret !== '' ? $secret : (string) ($config['password'] ?? '');
            }
            if (empty($config['username'])) {
                $config['username'] = 'root';
            }
        }

        return $this->storageFactory->create($driver === 's3' ? 's3_compatible' : $driver, $config);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function normalize(array $payload, ?array $existing): array
    {
        $driver = strtolower(trim((string) ($payload['driver'] ?? $existing['driver'] ?? 'local')));
        if (!in_array($driver, self::DRIVERS, true)) {
            throw new ValidationException(['driver' => ['invalid']]);
        }
        $name = trim((string) ($payload['name'] ?? $existing['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $config = $payload['config'] ?? null;
        if ($config === null && $existing !== null) {
            $config = json_decode((string) ($existing['config_json'] ?? '{}'), true);
        }
        if (!is_array($config)) {
            $config = [];
        }
        // UI "path" maps to local/SFTP root or object-storage prefix.
        if (isset($payload['path']) && is_string($payload['path']) && trim($payload['path']) !== '') {
            $path = trim($payload['path']);
            if ($driver === 's3_compatible' || $driver === 's3') {
                $config['prefix'] = $path;
            } else {
                $config['root'] = $path;
            }
        } elseif (isset($config['path']) && is_string($config['path']) && trim($config['path']) !== '') {
            $path = trim((string) $config['path']);
            unset($config['path']);
            if ($driver === 's3_compatible' || $driver === 's3') {
                $config['prefix'] = $path;
            } else {
                $config['root'] = $path;
            }
        }
        if ($driver === 'local' && empty($config['root'])) {
            $config['root'] = $this->paths->dataRoot() . '/vault/local';
        }
        $secretEnc = $existing['secret_enc'] ?? null;
        if (array_key_exists('secret', $payload)) {
            $plain = (string) $payload['secret'];
            $secretEnc = $plain !== '' ? $this->secrets->encrypt($plain) : null;
        }

        return [
            'name' => $name,
            'driver' => $driver,
            'config_json' => json_encode($config, JSON_THROW_ON_ERROR),
            'secret_enc' => $secretEnc,
            'notes' => $this->nullable($payload['notes'] ?? $existing['notes'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $config = json_decode((string) ($row['config_json'] ?? '{}'), true);
        if (!is_array($config)) {
            $config = [];
        }

        $path = (string) ($config['root'] ?? $config['prefix'] ?? '');

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'driver' => $row['driver'],
            'config' => $config,
            'path' => $path !== '' ? $path : null,
            'has_secret' => !empty($row['secret_enc']),
            'last_test_ok' => ($row['last_test_ok'] ?? null) === '1' || ($row['last_test_ok'] ?? null) === 1,
            'last_test_at' => $row['last_test_at'] ?? null,
            'last_test_error' => $row['last_test_error'] ?? null,
            'notes' => $row['notes'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    private function nullable(mixed $value): ?string
    {
        $s = trim((string) ($value ?? ''));

        return $s !== '' ? $s : null;
    }
}
