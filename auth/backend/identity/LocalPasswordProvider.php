<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Identity;

use CaptainPbx\CaptainCore\Security\Identity\IdentityProvider;
use CaptainPbx\CaptainCore\Security\PasswordHasher;
use CaptainPbx\Modules\Auth\Account\AccountRepository;

/**
 * Local DB web password. Distinct from PJSIP endpoint secrets on extensions.
 */
final class LocalPasswordProvider implements IdentityProvider
{
    public const ID = 'local';

    private ?string $dummyHash = null;

    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly PasswordHasher $hasher,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Local directory';
    }

    public function isImplemented(): bool
    {
        return true;
    }

    public function kind(): string
    {
        return IdentityProvider::KIND_PASSWORD;
    }

    public function tenantScoped(): bool
    {
        return false;
    }

    public function authenticatePassword(string $login, string $password): ?array
    {
        return $this->verifyStored($this->accounts->findByLogin($login), $password);
    }

    /**
     * @param array<string, mixed>|null $account
     * @return array<string, mixed>|null
     */
    public function verifyStored(?array $account, string $password): ?array
    {
        $hash = is_array($account) ? (string) ($account['password_hash'] ?? '') : $this->dummyHash();
        if ($hash === '') {
            $hash = $this->dummyHash();
        }
        $ok = $this->hasher->verify($password, $hash);
        if ($account === null || !$ok) {
            return null;
        }
        if ((string) ($account['provider'] ?? self::ID) !== self::ID) {
            return null;
        }

        return $account;
    }

    private function dummyHash(): string
    {
        if ($this->dummyHash === null) {
            $this->dummyHash = $this->hasher->hash('captain-dummy-password-not-used');
        }

        return $this->dummyHash;
    }
}
