<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Cdr\Importing;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Importing\ImportBulkTarget;
use CaptainPbx\CaptainCore\Importing\ImportRefs;

/**
 * Writes imported call history in batches. Years of calls are millions of rows, so rows go in many at a time,
 * calls already present are left alone, each row carries the import that wrote it (so undo is one delete), and the
 * daily report is rebuilt with one grouped query instead of loading every call.
 */
final class CdrBulkImport implements ImportBulkTarget
{
    /** Columns written for each call, in order. */
    private const COLUMNS = [
        'uniqueid', 'linkedid', 'sequence', 'source', 'destination', 'original_destination', 'start_at', 'answer_at',
        'end_at', 'duration', 'billsec', 'disposition', 'direction', 'did', 'trunk_name', 'trunk_id', 'ringsec',
        'orig_channel', 'import_job_id',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function kind(): string
    {
        return 'cdr_record';
    }

    /**
     * @param list<array<string, mixed>> $records Each with the keys the per-row import uses (source, start_at, ...).
     * @return int Calls written; calls already here (same linkedid) are skipped.
     */
    public function writeBatch(TenantContext $tenant, array $records, string $jobId, ImportRefs $refs): int
    {
        $calls = [];
        foreach ($records as $record) {
            $ref = trim((string) ($record['trunk_ref'] ?? ''));
            $resolved = $ref !== '' ? $refs->get($ref) : null;
            $record['trunk_id'] = is_string($resolved) && $resolved !== 'pending' ? $resolved : '';
            $calls[] = $record;
        }

        return $this->write($tenant, $calls, $jobId);
    }

    public function finish(TenantContext $tenant): void
    {
        $this->rebuildDaily($tenant);
    }

    /**
     * @param list<array<string, mixed>> $calls
     */
    private function write(TenantContext $tenant, array $calls, string $importJobId): int
    {
        if ($calls === []) {
            return 0;
        }
        $tenantId = $tenant->tenantId();
        $now = gmdate('Y-m-d H:i:s');
        $columns = ['id', 'tenant_id', 'created_at', 'updated_at', ...self::COLUMNS];
        $rows = [];
        $params = [];
        $seen = [];
        foreach ($calls as $call) {
            $linked = substr(trim((string) ($call['linkedid'] ?? '')) ?: trim((string) ($call['uniqueid'] ?? '')), 0, 64);
            if ($linked === '' || isset($seen[$linked])) {
                continue;
            }
            $seen[$linked] = true;
            $duration = (int) ($call['duration'] ?? 0);
            $billsec = (int) ($call['billsec'] ?? 0);
            $values = [
                Ulid::generate(),
                $tenantId,
                $now,
                $now,
                substr((string) ($call['uniqueid'] ?? $linked), 0, 64),
                $linked,
                0,
                substr((string) ($call['source'] ?? ''), 0, 64),
                substr((string) ($call['destination'] ?? ''), 0, 64),
                $this->nullable(substr((string) ($call['original_destination'] ?? ''), 0, 64)),
                $this->nullable((string) ($call['start_at'] ?? '')),
                $this->nullable((string) ($call['answer_at'] ?? '')),
                $this->nullable((string) ($call['end_at'] ?? '')),
                $duration,
                $billsec,
                substr((string) ($call['disposition'] ?? 'FAILED'), 0, 32),
                substr((string) ($call['direction'] ?? 'unknown'), 0, 16),
                $this->nullable(substr((string) ($call['did'] ?? ''), 0, 64)),
                $this->nullable(substr((string) ($call['trunk_name'] ?? ''), 0, 128)),
                $this->nullable((string) ($call['trunk_id'] ?? '')),
                max(0, $duration - $billsec),
                $this->nullable(substr((string) ($call['orig_channel'] ?? ''), 0, 128)),
                $importJobId,
            ];
            $rows[] = '(' . implode(', ', array_fill(0, count($values), '?')) . ')';
            array_push($params, ...$values);
        }
        if ($rows === []) {
            return 0;
        }
        $verb = $this->connection->driver() === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
        $sql = $verb . $this->qi('cdr_records')
            . ' (' . implode(', ', array_map(fn (string $c): string => $this->qi($c), $columns)) . ') VALUES '
            . implode(', ', $rows);

        return $this->connection->execute($sql, $params)->rowCount();
    }

    /**
     * Remove the calls one import wrote, a few thousand at a time.
     */
    public function removeImported(TenantContext $tenant, string $jobId): int
    {
        $removed = 0;
        $limit = $this->connection->driver() === 'sqlite' ? '' : ' LIMIT 5000';
        do {
            $n = $this->connection->execute(
                'DELETE FROM ' . $this->qi('cdr_records') . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND '
                . $this->qi('import_job_id') . ' = ?' . $limit,
                [$tenant->tenantId(), $jobId],
            )->rowCount();
            $removed += $n;
        } while ($limit !== '' && $n > 0);
        $this->rebuildDaily($tenant);

        return $removed;
    }

    public function countImported(TenantContext $tenant, string $jobId): int
    {
        $row = $this->connection->selectOne(
            'SELECT COUNT(*) AS n FROM ' . $this->qi('cdr_records') . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND '
            . $this->qi('import_job_id') . ' = ?',
            [$tenant->tenantId(), $jobId],
        );

        return (int) ($row['n'] ?? 0);
    }

    /**
     * Recount the daily call report for one organization from its call rows, in the database.
     */
    public function rebuildDaily(TenantContext $tenant): void
    {
        $day = $this->connection->driver() === 'sqlite'
            ? "strftime('%Y-%m-%d', " . $this->qi('start_at') . ')'
            : 'DATE_FORMAT(' . $this->qi('start_at') . ", '%Y-%m-%d')";
        $rows = $this->connection->select(
            'SELECT ' . $day . ' AS day, COUNT(*) AS calls, '
            . "SUM(CASE WHEN UPPER(disposition) = 'ANSWERED' THEN 1 ELSE 0 END) AS answered, "
            . 'SUM(billsec) AS talk, '
            . "SUM(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) AS inbound, "
            . "SUM(CASE WHEN direction = 'outbound' THEN 1 ELSE 0 END) AS outbound, "
            . "SUM(CASE WHEN direction = 'internal' THEN 1 ELSE 0 END) AS internal, "
            . "SUM(CASE WHEN direction = 'inbound' AND UPPER(disposition) <> 'ANSWERED' THEN 1 ELSE 0 END) AS missed "
            . 'FROM ' . $this->qi('cdr_records') . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND '
            . $this->qi('start_at') . ' IS NOT NULL GROUP BY ' . $day,
            [$tenant->tenantId()],
        );
        $this->connection->transactional(function () use ($tenant, $rows): void {
            $this->connection->execute(
                'DELETE FROM ' . $this->qi('cdr_report_daily') . ' WHERE ' . $this->qi('tenant_id') . ' = ?',
                [$tenant->tenantId()],
            );
            $now = gmdate('Y-m-d H:i:s');
            foreach (array_chunk($rows, 500) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as $row) {
                    $calls = (int) $row['calls'];
                    $answered = (int) $row['answered'];
                    $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push(
                        $params,
                        Ulid::generate(),
                        $tenant->tenantId(),
                        $now,
                        $now,
                        (string) $row['day'],
                        $calls,
                        $answered,
                        max(0, $calls - $answered),
                        (int) $row['talk'],
                        (int) $row['inbound'],
                        (int) $row['outbound'],
                        (int) $row['internal'],
                        (int) $row['missed'],
                    );
                }
                $this->connection->execute(
                    'INSERT INTO ' . $this->qi('cdr_report_daily')
                    . ' (id, tenant_id, created_at, updated_at, day, calls, answered, failed, talk_seconds, inbound, outbound, internal, missed) VALUES '
                    . implode(', ', $values),
                    $params,
                );
            }
        });
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }
}
