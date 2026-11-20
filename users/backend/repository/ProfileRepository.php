<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Repository;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;

final class ProfileRepository
{
    private readonly Records $records;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->global('users_profiles');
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
    public function findByAccount(string $accountId): ?array
    {
        $rows = $this->records->where(['auth_account_id' => $accountId]);

        return $rows[0] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): string
    {
        return $this->records->insert($data);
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
        $this->records->delete($id);
    }
}
