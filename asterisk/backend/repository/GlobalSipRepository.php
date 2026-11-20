<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Repository;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;

final class GlobalSipRepository
{
    private readonly Records $records;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->system('asterisk_global_sip');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        $rows = $this->records->all();

        return $rows[0] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(array $data): string
    {
        $existing = $this->current();
        if ($existing === null) {
            return $this->records->insert($data);
        }
        $this->records->update((string) $existing['id'], $data);

        return (string) $existing['id'];
    }
}
