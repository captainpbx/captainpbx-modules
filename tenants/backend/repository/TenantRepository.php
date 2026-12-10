<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Tenants\Repository;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;

final class TenantRepository implements TenantLookup
{
    private readonly Records $records;

    public function __construct(RecordsFactory $factory)
    {
        $this->records = $factory->global('tenants_tenants');
    }

    public function exists(string $tenantId): bool
    {
        return $this->find($tenantId) !== null;
    }

    public function slug(string $tenantId): ?string
    {
        $row = $this->find($tenantId);
        if ($row === null) {
            return null;
        }

        return (string) $row['slug'];
    }

    public function name(string $tenantId): ?string
    {
        $row = $this->find($tenantId);
        if ($row === null) {
            return null;
        }
        $name = trim((string) ($row['name'] ?? ''));

        return $name !== '' ? $name : (string) $row['slug'];
    }

    public function sipDomain(string $tenantId): ?string
    {
        $row = $this->find($tenantId);
        if ($row === null) {
            return null;
        }

        return $this->sipDomainOf($row);
    }

    public function idBySlugOrDomain(string $host): ?string
    {
        $want = strtolower(trim($host));
        if ($want === '') {
            return null;
        }
        $colon = strrpos($want, ':');
        if ($colon !== false && ctype_digit(substr($want, $colon + 1))) {
            $want = substr($want, 0, $colon);
        }
        $byDomain = $this->findBySipDomain($want);
        if ($byDomain !== null) {
            return (string) $byDomain['id'];
        }
        $bySlug = $this->findBySlug($want);
        if ($bySlug !== null) {
            return (string) $bySlug['id'];
        }

        return null;
    }

    public function license(string $tenantId): array
    {
        $row = $this->find($tenantId);
        if ($row === null) {
            return [
                'max_users' => TenantSip::DEFAULT_MAX_USERS,
                'max_extensions' => TenantSip::DEFAULT_MAX_EXTENSIONS,
                'max_supervisors' => TenantSip::DEFAULT_MAX_SUPERVISORS,
                'max_devices' => TenantSip::DEFAULT_MAX_DEVICES,
                'max_concurrent_calls' => TenantSip::DEFAULT_MAX_CONCURRENT_CALLS,
                'max_outbound_calls' => 0,
                'voicemail_max_mb' => TenantSip::DEFAULT_VOICEMAIL_MAX_MB,
                'cdr_records_days' => null,
                'recordings_days' => null,
            ];
        }

        return [
            'max_users' => $this->positiveOrDefault($row['max_users'] ?? null, TenantSip::DEFAULT_MAX_USERS),
            'max_extensions' => $this->positiveOrDefault($row['max_extensions'] ?? null, TenantSip::DEFAULT_MAX_EXTENSIONS),
            'max_supervisors' => $this->positiveOrDefault($row['max_supervisors'] ?? null, TenantSip::DEFAULT_MAX_SUPERVISORS),
            'max_devices' => $this->positiveOrDefault($row['max_devices'] ?? null, TenantSip::DEFAULT_MAX_DEVICES),
            'max_concurrent_calls' => $this->positiveOrDefault(
                $row['max_concurrent_calls'] ?? null,
                TenantSip::DEFAULT_MAX_CONCURRENT_CALLS,
            ),
            'max_outbound_calls' => max(0, (int) ($row['max_outbound_calls'] ?? 0)),
            'voicemail_max_mb' => $this->positiveOrDefault(
                $row['voicemail_max_mb'] ?? null,
                TenantSip::DEFAULT_VOICEMAIL_MAX_MB,
            ),
            'cdr_records_days' => $this->nullableDays($row['cdr_records_days'] ?? null),
            'recordings_days' => $this->nullableDays($row['recordings_days'] ?? null),
        ];
    }

    /**
     * @return list<array{
     *     id: string,
     *     slug: string,
     *     sip_domain: string,
     *     short_code: string,
     *     max_concurrent_calls: int,
     *     max_outbound_calls: int,
     *     accept_unidentified_sip: bool
     * }>
     */
    public function activeTenants(): array
    {
        $out = [];
        foreach ($this->all() as $row) {
            if ((string) $row['status'] !== 'active') {
                continue;
            }
            $license = $this->license((string) $row['id']);
            $out[] = [
                'id' => (string) $row['id'],
                'slug' => (string) $row['slug'],
                'sip_domain' => $this->sipDomainOf($row),
                'short_code' => $this->shortCodeOf($row),
                'max_concurrent_calls' => $license['max_concurrent_calls'],
                'max_outbound_calls' => $license['max_outbound_calls'],
                'accept_unidentified_sip' => $this->asFlag($row['accept_unidentified_sip'] ?? 0),
            ];
        }

        return $out;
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
    public function findBySlug(string $slug): ?array
    {
        $rows = $this->records->where(['slug' => $slug]);

        return $rows[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySipDomain(string $sipDomain): ?array
    {
        $want = strtolower(trim($sipDomain));
        foreach ($this->all() as $row) {
            if (strtolower($this->sipDomainOf($row)) === $want) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByShortCode(string $shortCode): ?array
    {
        $want = trim($shortCode);
        foreach ($this->all() as $row) {
            if ($this->shortCodeOf($row) === $want) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->records->all();
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $rows;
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

    /**
     * @param array<string, mixed> $row
     */
    public function sipDomainOf(array $row): string
    {
        $raw = strtolower(trim((string) ($row['sip_domain'] ?? '')));
        if ($raw !== '') {
            return $raw;
        }
        try {
            return TenantSip::defaultDomain((string) $row['slug']);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public function shortCodeOf(array $row): string
    {
        return trim((string) ($row['short_code'] ?? ''));
    }

    private function positiveOrDefault(mixed $value, int $default): int
    {
        $n = (int) ($value ?? 0);

        return $n > 0 ? $n : $default;
    }

    private function nullableDays(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;

        return $n > 0 ? $n : null;
    }

    private function asFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));

            return in_array($v, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
