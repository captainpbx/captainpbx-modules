<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Account;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use JsonException;

final class PreferenceRepository
{
    private readonly Records $records;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->global('auth_account_preferences');
    }

    /**
     * @return array<string, mixed>
     */
    public function forAccount(string $accountId): array
    {
        $row = $this->records->where(['account_id' => $accountId])[0] ?? null;
        if ($row === null) {
            return [];
        }

        return $this->decode($row['preferences'] ?? null);
    }

    /**
     * @param array<string, mixed> $preferences
     */
    public function save(string $accountId, array $preferences): void
    {
        try {
            $encoded = json_encode($preferences, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $encoded = '{}';
        }
        $existing = $this->records->where(['account_id' => $accountId])[0] ?? null;
        if ($existing === null) {
            $this->records->insert([
                'account_id' => $accountId,
                'preferences' => $encoded,
            ]);

            return;
        }
        $this->records->update((string) $existing['id'], ['preferences' => $encoded]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }
}
