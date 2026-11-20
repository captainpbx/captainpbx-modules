<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Account;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Security\AccountDirectory;

final class AccountRepository implements AccountDirectory
{
    private readonly Records $records;
    private readonly Records $preferences;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->global('auth_accounts');
        $this->preferences = $factory->global('auth_account_preferences');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->records->find($id);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByLogin(string $login): ?array
    {
        $login = strtolower(trim($login));
        if ($login === '') {
            return null;
        }
        $byEmail = $this->records->where(['email' => $login]);
        if ($byEmail !== []) {
            return $byEmail[0];
        }
        $byName = $this->records->where(['username' => $login]);
        foreach ($byName as $row) {
            if ((int) ($row['is_platform_admin'] ?? 0) === 1) {
                return $row;
            }
        }
        if (count($byName) === 1) {
            return $byName[0];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): string
    {
        $data['provider'] = (string) ($data['provider'] ?? 'local');
        if (!array_key_exists('external_subject', $data)) {
            $data['external_subject'] = null;
        }

        return $this->records->insert($data);
    }

    /**
     * @return list<array{id: string, username: string, email: ?string, status: string, platform_readonly: bool}>
     */
    public function listPlatformAdmins(): array
    {
        $out = [];
        foreach ($this->records->all() as $row) {
            if ((int) ($row['is_platform_admin'] ?? 0) !== 1) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'username' => (string) ($row['username'] ?? ''),
                'email' => isset($row['email']) && is_string($row['email']) && $row['email'] !== ''
                    ? (string) $row['email']
                    : null,
                'status' => (string) ($row['status'] ?? 'active'),
                'platform_readonly' => (int) ($row['platform_readonly'] ?? 0) === 1,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['username'], $b['username']));

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(string $id, array $data): void
    {
        $this->records->update($id, $data);
    }

    public function delete(string $id): void
    {
        foreach ($this->preferences->where(['account_id' => $id]) as $row) {
            $this->preferences->delete((string) $row['id']);
        }
        $this->records->delete($id);
    }

    public function createPlatformAdmin(string $username, ?string $email, string $passwordHash, bool $readonly = false): string
    {
        $username = strtolower(trim($username));
        $email = $email !== null ? strtolower(trim($email)) : null;
        if ($email === '') {
            $email = null;
        }

        return $this->insert([
            'id' => Ulid::generate(),
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'status' => 'active',
            'is_platform_admin' => 1,
            'platform_readonly' => $readonly ? 1 : 0,
            'failed_login_count' => 0,
            'locked_until' => null,
            'last_login_at' => null,
            'password_changed_at' => null,
            'provider' => 'local',
            'external_subject' => null,
        ]);
    }

    public function createLocal(string $username, ?string $email, string $passwordHash): string
    {
        $username = strtolower(trim($username));
        $email = $email !== null ? strtolower(trim($email)) : null;
        if ($email === '') {
            $email = null;
        }

        return $this->insert([
            'id' => Ulid::generate(),
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'status' => 'active',
            'is_platform_admin' => 0,
            'failed_login_count' => 0,
            'locked_until' => null,
            'last_login_at' => null,
            'password_changed_at' => null,
            'provider' => 'local',
            'external_subject' => null,
        ]);
    }
}
