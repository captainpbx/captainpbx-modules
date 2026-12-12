<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;
use CaptainPbx\CaptainCore\Database\Ulid;

/** Carries past transcription usage into the usage records, so monthly caps keep counting after the upgrade. */
return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '006';
    }

    public function description(): string
    {
        return 'usage_backfill';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        $known = [];
        foreach ($schema->select("SELECT tenant_id, request_key FROM captainai_usage_records WHERE request_key LIKE 'old:%'") as $r) {
            $known[(string) $r['tenant_id'] . '|' . (string) $r['request_key']] = true;
        }
        $totals = [];
        foreach ($schema->select('SELECT id, tenant_id, kind, source_type, source_id, linkedid, owner_user_id, provider, usage_seconds, created_at FROM captainai_conversations WHERE usage_seconds > 0') as $c) {
            $tenant = (string) $c['tenant_id'];
            $at = substr((string) $c['created_at'], 0, 19);
            $period = substr($at, 0, 4) . substr($at, 5, 2);
            $seconds = (int) $c['usage_seconds'];
            $totals[$tenant][$period] = ($totals[$tenant][$period] ?? 0) + $seconds;
            $this->add($schema, $known, $tenant, 'old:' . $c['id'], $period, $at, $seconds, [
                'vendor' => (string) $c['provider'],
                'source_module' => (string) $c['kind'] === 'voicemail' ? 'voicemail' : 'recordings',
                'source_type' => (string) $c['source_type'],
                'source_id' => (string) $c['source_id'],
                'linkedid' => $c['linkedid'],
                'user_id' => $c['owner_user_id'],
            ]);
        }
        // Usage whose Activity entry was deleted is still in the monthly ledger.
        $ledger = [];
        foreach ($schema->select('SELECT tenant_id, period, seconds_used FROM captainai_usage_ledger') as $l) {
            $tenant = (string) $l['tenant_id'];
            $period = (string) $l['period'];
            $ledger[$tenant][$period] = ($ledger[$tenant][$period] ?? 0) + (int) $l['seconds_used'];
        }
        foreach ($ledger as $tenant => $periods) {
            foreach ($periods as $period => $seconds) {
                $period = (string) $period;
                $rest = $seconds - ($totals[$tenant][$period] ?? 0);
                if ($rest > 0 && preg_match('/^\d{6}$/', $period) === 1) {
                    $at = substr($period, 0, 4) . '-' . substr($period, 4, 2) . '-01 00:00:00';
                    $this->add($schema, $known, (string) $tenant, 'old:ledger:' . $period, $period, $at, $rest, []);
                }
            }
        }
        $schema->execute("UPDATE captainai_jobs SET reserved_seconds = 60 WHERE status IN ('queued', 'processing') AND reserved_seconds IS NULL");
    }

    /**
     * @param array<string, true> $known
     * @param array<string, mixed> $x
     */
    private function add(Schema $schema, array $known, string $tenant, string $key, string $period, string $at, int $seconds, array $x): void
    {
        if (isset($known[$tenant . '|' . $key])) {
            return;
        }
        $row = [
            'id' => Ulid::generate(), 'tenant_id' => $tenant, 'request_key' => $key, 'period' => $period,
            'occurred_at' => $at, 'feature' => 'transcription', 'unit' => 'seconds', 'quantity' => $seconds,
            'cap_seconds' => $seconds, 'estimated' => 1, 'result' => 'success', 'vendor' => (string) ($x['vendor'] ?? ''),
            'model' => '', 'key_owner' => 'platform', 'source_module' => (string) ($x['source_module'] ?? ''),
            'source_type' => (string) ($x['source_type'] ?? ''), 'source_id' => (string) ($x['source_id'] ?? ''),
            'linkedid' => $x['linkedid'] ?? null, 'user_id' => ($x['user_id'] ?? '') ?: null,
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        // Later dropped, but still required on databases that reach this step first.
        if ($schema->hasColumn('captainai_usage_records', 'currency')) {
            $row['currency'] = '';
        }
        $schema->execute(
            'INSERT INTO captainai_usage_records (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row),
        );
    }
};
