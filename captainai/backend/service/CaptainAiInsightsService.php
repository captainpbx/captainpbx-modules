<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;

/** The transcription report and the list of transcripts of one organization. Voice agents and speech are never part of it. */
final class CaptainAiInsightsService
{
    /** Searching reads the saved texts, so it stops after this many. */
    public const SEARCH_LIMIT = 300;

    private const MOODS = ['positive', 'neutral', 'negative', 'unknown'];

    public function __construct(
        private readonly Connection $db,
        private readonly RecordsFactory $factory,
        private readonly CaptainAiOwnerResolver $owners,
        private readonly TranscriptDocument $transcripts,
    ) {
    }

    /**
     * Amounts come from the usage records, so deleting a transcript does not change them.
     *
     * @return array<string, mixed>
     */
    public function report(string $tenantId, int $days): array
    {
        [$days, $first] = self::period($days);
        $before = gmdate('Y-m-d', strtotime($first . ' UTC') - $days * 86400);
        $byDay = [];
        for ($i = 0; $i < $days; ++$i) {
            $byDay[gmdate('Y-m-d', strtotime($first . ' UTC') + $i * 86400)] = ['call' => 0, 'voicemail' => 0];
        }
        $none = ['call' => 0, 'voicemail' => 0];
        $now = ['count' => $none, 'seconds' => $none];
        $old = ['count' => 0, 'seconds' => 0];
        foreach ($this->db->select(
            "SELECT SUBSTR(occurred_at, 1, 10) AS d, CASE WHEN source_module = 'voicemail' OR source_type LIKE '%voicemail%' THEN 'voicemail' ELSE 'call' END AS kind,"
            . " SUM(CASE WHEN result = 'success' THEN 1 ELSE 0 END) AS n, SUM(quantity) AS s FROM captainai_usage_records"
            . " WHERE tenant_id = ? AND feature = 'transcription' AND unit = 'seconds' AND occurred_at >= ? GROUP BY 1, 2",
            [$tenantId, $before . ' 00:00:00'],
        ) as $r) {
            $kind = (string) $r['kind'];
            $day = (string) $r['d'];
            if (isset($byDay[$day])) {
                $byDay[$day][$kind] += (int) $r['s'];
                $now['count'][$kind] += (int) $r['n'];
                $now['seconds'][$kind] += (int) $r['s'];
            } elseif ($day < $first) {
                $old['count'] += (int) $r['n'];
                $old['seconds'] += (int) $r['s'];
            }
        }

        $ctx = TenantContext::forTenant($tenantId);
        $moods = array_fill_keys(self::MOODS, 0);
        $people = [];
        foreach ($this->db->select(
            'SELECT sentiment_overall AS mood, owner_user_id AS person, COUNT(*) AS n, SUM(usage_seconds) AS s FROM captainai_conversations WHERE tenant_id = ? AND created_at >= ? GROUP BY sentiment_overall, owner_user_id',
            [$tenantId, $first . ' 00:00:00'],
        ) as $r) {
            $moods[self::mood($r['mood'])] += (int) $r['n'];
            $id = (string) ($r['person'] ?? '');
            if ($id !== '') {
                $people[$id] = ['count' => ($people[$id]['count'] ?? 0) + (int) $r['n'], 'seconds' => ($people[$id]['seconds'] ?? 0) + (int) $r['s']];
            }
        }
        uasort($people, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $top = [];
        foreach (array_slice($people, 0, 5, true) as $id => $p) {
            $top[] = ['id' => (string) $id, 'name' => $this->person((string) $id)] + $p;
        }

        $failed = ['failed' => 0, 'capped' => 0];
        foreach ($this->db->select(
            "SELECT status, COUNT(*) AS n FROM captainai_jobs WHERE tenant_id = ? AND created_at >= ? AND status IN ('failed', 'capped') GROUP BY status",
            [$tenantId, $first . ' 00:00:00'],
        ) as $r) {
            $failed[(string) $r['status']] = (int) $r['n'];
        }

        $attention = $this->db->select(
            "SELECT * FROM captainai_conversations WHERE tenant_id = ? AND created_at >= ? AND sentiment_overall = 'negative' ORDER BY created_at DESC, id DESC LIMIT 5",
            [$tenantId, $first . ' 00:00:00'],
        );

        return [
            'days' => $days,
            'count' => $now['count'],
            'seconds' => $now['seconds'],
            'before' => $old,
            'by_day' => $byDay,
            'moods' => $moods,
            'people' => $top,
            'failed' => $failed,
            'attention' => array_map(fn (array $r): array => $this->present($ctx, $r, $this->document($r)), $attention),
        ];
    }

    /**
     * @param array{days?: int, kind?: string, mood?: string, failed?: bool, q?: string, from?: string, to?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function transcripts(string $tenantId, array $filters, int $page, int $perPage = 25): array
    {
        [, $first] = self::period($filters['days'] ?? 30);
        $ctx = TenantContext::forTenant($tenantId);
        $page = max(1, $page);
        $failed = $filters['failed'] ?? false;
        $table = $failed ? 'captainai_jobs' : 'captainai_conversations';
        $where = ' WHERE tenant_id = ? AND created_at >= ?' . ($failed ? " AND status IN ('failed', 'capped')" : '');
        $params = [$tenantId, $first . ' 00:00:00'];
        [$from, $end] = CaptainAiUsageService::dates($filters['from'] ?? '', $filters['to'] ?? '');
        if ($from !== '' || $end !== '') {
            $params[1] = $from !== '' ? $from : '1970-01-01 00:00:00';
            if ($end !== '') {
                $where .= ' AND created_at < ?';
                $params[] = $end;
            }
        }
        $kind = $filters['kind'] ?? '';
        if (in_array($kind, ['call', 'voicemail'], true)) {
            $where .= $failed ? ' AND source_type ' . ($kind === 'call' ? 'NOT ' : '') . "LIKE '%voicemail%'" : ' AND kind = ?';
            if (!$failed) {
                $params[] = $kind;
            }
        }
        $mood = $filters['mood'] ?? '';
        if (!$failed && in_array($mood, self::MOODS, true)) {
            $where .= $mood === 'unknown' ? " AND (sentiment_overall IS NULL OR sentiment_overall NOT IN ('positive', 'neutral', 'negative'))" : ' AND sentiment_overall = ?';
            if ($mood !== 'unknown') {
                $params[] = $mood;
            }
        }
        $order = ' ORDER BY created_at DESC, id DESC LIMIT ';
        $q = mb_strtolower(mb_substr(trim($filters['q'] ?? ''), 0, 64));
        if ($q !== '') {
            $found = [];
            foreach ($this->db->select('SELECT * FROM ' . $table . $where . $order . self::SEARCH_LIMIT, $params) as $r) {
                $doc = $failed ? [] : $this->document($r);
                $row = $this->present($ctx, $r, $doc);
                $text = implode("\n", [...array_values($row['party_a']), ...array_values($row['party_b']), $row['person'], $row['text'], (string) ($doc['transcript'] ?? '')]);
                if (str_contains(mb_strtolower($text), $q)) {
                    $found[] = $row;
                }
            }

            return ['rows' => array_slice($found, ($page - 1) * $perPage, $perPage), 'total' => count($found), 'page' => $page, 'per_page' => $perPage];
        }
        $total = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM ' . $table . $where, $params)['n'] ?? 0);
        $rows = $this->db->select('SELECT * FROM ' . $table . $where . $order . $perPage . ' OFFSET ' . (($page - 1) * $perPage), $params);

        return [
            'rows' => array_map(fn (array $r): array => $this->present($ctx, $r, $failed ? [] : $this->document($r)), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /** @return array{0: int, 1: string} the days and the first of them */
    private static function period(int $days): array
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;

        return [$days, gmdate('Y-m-d', time() - ($days - 1) * 86400)];
    }

    private static function mood(mixed $mood): string
    {
        return in_array($mood, self::MOODS, true) ? (string) $mood : 'unknown';
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function document(array $r): array
    {
        $path = (string) ($r['transcript_path'] ?? '');
        $doc = $path !== '' && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($doc) ? $this->transcripts->ensureTranscript($doc) : [];
    }

    /**
     * @param array<string, mixed> $r a transcript, or a job that failed
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private function present(TenantContext $ctx, array $r, array $doc): array
    {
        $source = (string) ($r['source_type'] ?? '');
        $parties = $this->owners->parties((string) $ctx->tenantId(), $source, (string) ($r['source_id'] ?? ''));
        $text = trim((string) ($doc['summary'] ?? ''));
        if ($text === '') {
            $text = implode(' ', array_slice(array_map(static fn (array $u): string => (string) $u['text'], array_values(array_filter((array) ($doc['utterances'] ?? []), 'is_array'))), 0, 4));
        }
        $owner = (string) ($r['owner_user_id'] ?? '');

        return [
            'id' => (string) $r['id'],
            'at' => (string) $r['created_at'],
            'kind' => str_contains($source, 'voicemail') || ($r['kind'] ?? '') === 'voicemail' ? 'voicemail' : 'call',
            'party_a' => $parties['a'],
            'party_b' => $parties['b'],
            'person' => $owner === '' ? '' : $this->person($owner),
            'mood' => self::mood($r['sentiment_overall'] ?? null),
            'status' => (string) $r['status'],
            'error' => array_key_exists('error', $r) && in_array($r['status'], ['failed', 'capped'], true) ? (string) $r['error'] : '',
            'seconds' => (int) $r['usage_seconds'],
            'text' => mb_strlen($text) > 400 ? mb_substr($text, 0, 399) . '…' : $text,
            'readable' => $doc !== [],
        ];
    }

    private function person(string $id): string
    {
        return (string) ($this->factory->global('users_profiles')->find($id)['display_name'] ?? '');
    }
}
