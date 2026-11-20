<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

final class VaultScheduleService
{
    public function __construct(
        private readonly RecordsFactory $factory,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $out = [];
        foreach ($this->factory->system('vault_schedules')->all() as $row) {
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $fields = $this->normalize($payload, null);
        $id = $this->factory->system('vault_schedules')->insert($fields);

        return $this->publicRow($this->factory->system('vault_schedules')->find($id) ?? $fields + ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $existing = $this->factory->system('vault_schedules')->find($id);
        if ($existing === null) {
            throw new ValidationException(['id' => ['not_found']]);
        }
        $this->factory->system('vault_schedules')->update($id, $this->normalize($payload, $existing));

        return $this->publicRow($this->factory->system('vault_schedules')->find($id) ?? $existing);
    }

    public function delete(string $id): void
    {
        $this->factory->system('vault_schedules')->delete($id);
    }

    public function touchLastRun(string $id): void
    {
        $this->factory->system('vault_schedules')->update($id, [
            'last_run_at' => gmdate('c'),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function dueEnabled(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $out = [];
        foreach ($this->factory->system('vault_schedules')->where(['enabled' => '1']) as $row) {
            $public = $this->publicRow($row);
            if ($this->isDue($public, $now)) {
                $out[] = $public;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function normalize(array $payload, ?array $existing): array
    {
        $name = trim((string) ($payload['name'] ?? $existing['name'] ?? ''));
        $destinationId = trim((string) ($payload['destination_id'] ?? $existing['destination_id'] ?? ''));
        $cron = trim((string) ($payload['cron'] ?? $existing['cron'] ?? 'daily@02:00'));
        if ($name === '' || $destinationId === '') {
            throw new ValidationException(['name' => ['required'], 'destination_id' => ['required']]);
        }
        $packs = $payload['packs'] ?? null;
        if ($packs === null && $existing !== null) {
            $packs = json_decode((string) ($existing['packs_json'] ?? 'null'), true);
        }
        $enabled = !empty($payload['enabled'] ?? (($existing['enabled'] ?? '1') === '1'));

        $historyDays = isset($payload['history_days'])
            ? (int) $payload['history_days']
            : (isset($existing['history_days']) ? (int) $existing['history_days'] : 30);
        if ($historyDays < 1) {
            $historyDays = 30;
        }
        if ($historyDays > 3650) {
            $historyDays = 3650;
        }

        return [
            'name' => $name,
            'destination_id' => $destinationId,
            'cron' => $cron !== '' ? $cron : 'daily@02:00',
            'packs_json' => is_array($packs) ? json_encode(array_values($packs), JSON_THROW_ON_ERROR) : null,
            'retention_count' => isset($payload['retention_count']) ? (int) $payload['retention_count'] : ($existing['retention_count'] ?? 7),
            'history_days' => $historyDays,
            'enabled' => $enabled ? '1' : '0',
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function isDue(array $schedule, DateTimeImmutable $now): bool
    {
        $cron = (string) ($schedule['cron'] ?? 'daily@02:00');
        $lastRaw = $schedule['last_run_at'] ?? null;
        $last = null;
        if (is_string($lastRaw) && $lastRaw !== '') {
            try {
                $last = new DateTimeImmutable($lastRaw);
            } catch (\Throwable) {
                $last = null;
            }
        }

        if ($cron === 'hourly' || str_starts_with($cron, 'hourly')) {
            if ($last === null) {
                return true;
            }

            return $last->getTimestamp() <= $now->getTimestamp() - 3500;
        }

        if (preg_match('/^every:(\d+)h$/i', $cron, $m)) {
            $hours = max(1, (int) $m[1]);
            if ($last === null) {
                return true;
            }

            return $last->getTimestamp() <= $now->getTimestamp() - ($hours * 3600 - 120);
        }

        if (preg_match('/^daily@(\d{2}):(\d{2})$/', $cron, $m)) {
            $target = $now->setTime((int) $m[1], (int) $m[2], 0);
            if ($now < $target) {
                return false;
            }
            if ($last === null) {
                return true;
            }

            return $last->format('Y-m-d') !== $now->format('Y-m-d') || $last < $target;
        }

        if (preg_match('/^weekly:([0-6])@(\d{2}):(\d{2})$/', $cron, $m)) {
            $dow = (int) $m[1];
            if ((int) $now->format('w') !== $dow) {
                return false;
            }
            $target = $now->setTime((int) $m[2], (int) $m[3], 0);
            if ($now < $target) {
                return false;
            }
            if ($last === null) {
                return true;
            }

            return $last->format('Y-m-d') !== $now->format('Y-m-d');
        }

        // Legacy "daily" / unknown → once per day
        if ($last === null) {
            return true;
        }

        return $last->format('Y-m-d') !== $now->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $packs = json_decode((string) ($row['packs_json'] ?? 'null'), true);

        return [
            'id' => $row['id'] ?? null,
            'name' => $row['name'] ?? null,
            'destination_id' => $row['destination_id'] ?? null,
            'cron' => $row['cron'] ?? null,
            'packs' => is_array($packs) ? $packs : null,
            'retention_count' => isset($row['retention_count']) ? (int) $row['retention_count'] : null,
            'history_days' => isset($row['history_days']) ? (int) $row['history_days'] : 30,
            'enabled' => ($row['enabled'] ?? '0') === '1',
            'last_run_at' => $row['last_run_at'] ?? null,
        ];
    }
}
