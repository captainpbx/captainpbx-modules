<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Security\SecretBox;

final class ImportItemSecrets
{
    /** @var list<string> */
    private const SECRET_KEYS = ['secret', 'sip_secret', 'pin', 'vm_pin', 'password', 'password_hash'];

    public function __construct(
        private readonly SecretBox $box,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encrypt(array $payload): string
    {
        return $this->box->encrypt(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function decrypt(?string $cipher): array
    {
        if ($cipher === null || $cipher === '') {
            return [];
        }
        if (!$this->box->isEncrypted($cipher)) {
            $decoded = json_decode($cipher, true);

            return is_array($decoded) ? $decoded : [];
        }
        $decoded = json_decode($this->box->decrypt($cipher), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function mask(array $payload): array
    {
        if (isset($payload['secret_policy']) && is_string($payload['secret_policy'])) {
            $state = (string) $payload['secret_policy'];
            if ($state === 'keep') {
                $state = 'kept';
            }
            $payload['secret'] = ['secret' => $state];
            unset($payload['secret_policy']);
        }
        foreach (self::SECRET_KEYS as $key) {
            if (!array_key_exists($key, $payload) || (is_array($payload[$key]) && isset($payload[$key]['secret']))) {
                continue;
            }
            $payload[$key] = ['secret' => $this->state($key, $payload[$key])];
        }

        return $payload;
    }

    private function state(string $key, mixed $value): string
    {
        if (is_array($value) && isset($value['secret']) && is_string($value['secret'])) {
            return $value['secret'];
        }
        if ($key === 'secret' || $key === 'sip_secret') {
            $flag = is_array($value) ? '' : (string) $value;
            if ($flag === '' || $flag === 'new') {
                return $flag === 'new' ? 'new' : 'none';
            }

            return 'kept';
        }
        if ($value === null || $value === '') {
            return 'none';
        }

        return 'kept';
    }
}
