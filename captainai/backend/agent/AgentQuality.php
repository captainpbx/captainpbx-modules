<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\CallLineQuality;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** How fast and how clean AI calls were. The bridge measures, this class grades and reports. */
final class AgentQuality
{
    public const GRADES = ['good', 'fair', 'poor'];

    private const TABLE = 'captainai_agent_sessions';

    /** Whole numbers the bridge may report, with the largest value that makes sense. */
    private const NUMBERS = [
        'claim_ms' => 60000, 'connect_ms' => 60000, 'ready_ms' => 60000, 'first_ms' => 120000, 'tries' => 10, 'turns' => 1000,
        'reply_ms' => 60000, 'reply_p95_ms' => 60000, 'reply_max_ms' => 60000, 'stt_ms' => 60000, 'llm_ms' => 60000, 'tts_ms' => 60000,
        'vendor_ms' => 60000, 'rtt_ms' => 60000, 'rtt_max_ms' => 60000, 'received_pct' => 100, 'jitter_ms' => 10000, 'gap_max_ms' => 3600000,
        'clip_permille' => 1000, 'pauses' => 10000, 'pause_ms' => 3600000, 'interrupts' => 10000, 'caller_talk_ms' => 7200000, 'agent_talk_ms' => 7200000,
    ];

    /** Reported number => column used in totals. */
    private const COLUMNS = ['reply_ms' => 'q_reply', 'first_ms' => 'q_first', 'stt_ms' => 'q_stt', 'llm_ms' => 'q_llm', 'tts_ms' => 'q_tts', 'rtt_ms' => 'q_rtt', 'jitter_ms' => 'q_jitter', 'pauses' => 'q_pauses'];

    /** Issue => [number, fair from, poor from]. */
    private const LIMITS = [
        'slow_reply' => ['reply_ms', 1800, 3000],
        'slow_turns' => ['reply_p95_ms', 4000, 7000],
        'slow_start' => ['first_ms', 4000, 7000],
        'network' => ['rtt_ms', 300, 600],
        'jitter' => ['jitter_ms', 30, 60],
        'pauses' => ['pauses', 2, 6],
        'clipping' => ['clip_permille', 10, 50],
    ];

    private const QUIET_DB = -40;

    private const MOS_FAIR = 400;

    private const MOS_POOR = 350;

    /** Minutes after a call in which the phone system's measurement is looked for. */
    private const LINE_MINUTES = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly RecordsFactory $factory,
        /** @var iterable<CallLineQuality> */
        #[AutowireIterator('captain.call_line_quality')]
        private readonly iterable $lines = [],
    ) {
    }

    /**
     * The rules behind the grade, as the screens explain them: which number, and from where it is fair or poor.
     *
     * @return list<array{issue: string, number: string, fair: int|null, poor: int|null, below: bool}>
     */
    public static function rules(): array
    {
        $out = [];
        foreach (self::LIMITS as $issue => [$number, $fair, $poor]) {
            $out[] = ['issue' => $issue, 'number' => $number, 'fair' => $fair, 'poor' => $poor, 'below' => false];
        }

        return [
            ...$out,
            ['issue' => 'line', 'number' => 'mos', 'fair' => self::MOS_FAIR, 'poor' => self::MOS_POOR, 'below' => true],
            ['issue' => 'quiet', 'number' => 'level_db', 'fair' => self::QUIET_DB, 'poor' => null, 'below' => true],
            ['issue' => 'reconnect', 'number' => 'tries', 'fair' => 2, 'poor' => null, 'below' => false],
        ];
    }

    /**
     * Columns to save for a finished call. Empty when the bridge measured nothing.
     *
     * @return array<string, mixed>
     */
    public static function columns(mixed $in, string $reason): array
    {
        $q = self::clean($in);
        if ($q === []) {
            return [];
        }
        $out = ['quality' => json_encode($q, JSON_THROW_ON_ERROR)] + self::graded($q, $reason);
        foreach (self::COLUMNS as $k => $column) {
            $out[$column] = $q[$k] ?? null;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function clean(mixed $in): array
    {
        if (!is_array($in) || $in === []) {
            return [];
        }
        $q = [];
        foreach (self::NUMBERS as $k => $most) {
            $q[$k] = is_int($in[$k] ?? null) || is_float($in[$k] ?? null) ? max(0, min($most, (int) round($in[$k]))) : null;
        }
        $db = $in['level_db'] ?? null;
        $q['level_db'] = is_int($db) || is_float($db) ? max(-96, min(0, (int) round($db))) : null;
        $word = static fn (mixed $v): string => is_string($v) ? substr(preg_replace('/[^A-Za-z0-9_]/', '', $v) ?? '', 0, 48) : '';
        $q['warnings'] = array_values(array_filter(array_map($word, is_array($in['warnings'] ?? null) ? array_slice($in['warnings'], 0, 10) : [])));
        $q['error'] = $word($in['error'] ?? '');
        if ($q['error'] !== '') {
            // The vendor's own explanation. Long codes in it could be keys or addresses, so they are left out.
            $text = mb_scrub(is_string($in['error_text'] ?? null) ? $in['error_text'] : '');
            $q['error_text'] = mb_substr(trim(preg_replace(['/[\p{C}\s]+/u', '/\S*[A-Za-z0-9_-]{24,}\S*/'], [' ', '…'], $text) ?? ''), 0, 200);
            $q['error_vendor'] = strtolower($word($in['error_vendor'] ?? ''));
        }

        return $q;
    }

    /**
     * @param array<string, mixed> $q cleaned numbers, with line when known
     * @return array{q_grade: string|null, q_issues: string|null}
     */
    private static function graded(array $q, string $reason): array
    {
        $issues = [];
        $worst = 0;
        $add = static function (string $issue, int $level) use (&$issues, &$worst): void {
            $issues[] = $issue;
            $worst = max($worst, $level);
        };
        if (in_array($reason, ['vendor_error', 'vendor_slow', 'too_slow', 'bridge_slow'], true)) {
            $add('ai_failed', 2);
        } elseif ($reason === 'no_audio' || $reason === 'phone_error') {
            $add('line', 2);
        }
        foreach (self::LIMITS as $issue => [$k, $fair, $poor]) {
            $v = $q[$k] ?? null;
            if ($v !== null && $v >= $fair) {
                $add($issue, $v >= $poor ? 2 : 1);
            }
        }
        if (($q['level_db'] ?? null) !== null && $q['level_db'] < self::QUIET_DB) {
            $add('quiet', 1);
        }
        if (($q['tries'] ?? 0) > 1) {
            $add('reconnect', 1);
        }
        $mos = (int) ($q['line']['mos_x100'] ?? 0);
        if ($mos > 0 && $mos < self::MOS_FAIR && !in_array('line', $issues, true)) {
            $add('line', $mos < self::MOS_POOR ? 2 : 1);
        }
        // Without a word from the agent there is nothing to call good.
        $measured = $issues !== [] || ($q['first_ms'] ?? null) !== null;

        return ['q_grade' => $measured ? self::GRADES[$worst] : null, 'q_issues' => $issues !== [] ? implode(',', $issues) : null];
    }

    /** A call the bridge could not report: it failed. */
    public function failed(string $session): void
    {
        $this->db->execute('UPDATE ' . self::TABLE . " SET q_grade = 'poor', q_issues = 'ai_failed' WHERE session_id = ? AND q_grade IS NULL", [$session]);
    }

    /** Adds the phone system's own measurement, which arrives after the call has ended. */
    public function addLines(): int
    {
        $rows = $this->db->select(
            'SELECT id, tenant_id, linkedid, reason, quality FROM ' . self::TABLE . " WHERE status = 'ended' AND q_mos IS NULL AND quality IS NOT NULL AND linkedid IS NOT NULL AND ended_at >= ? ORDER BY ended_at DESC LIMIT 500",
            [gmdate('Y-m-d H:i:s', time() - 60 * self::LINE_MINUTES)],
        );
        $byTenant = [];
        foreach ($rows as $r) {
            $byTenant[(string) $r['tenant_id']][] = $r;
        }
        $n = 0;
        foreach ($byTenant as $tenant => $list) {
            $ctx = TenantContext::forTenant($tenant);
            $found = [];
            foreach ($this->lines as $source) {
                $found += $source->lineQuality($ctx, array_map('strval', array_column($list, 'linkedid')));
            }
            foreach ($list as $r) {
                $line = $found[(string) $r['linkedid']] ?? null;
                $q = json_decode((string) $r['quality'], true);
                if ($line === null || !is_array($q)) {
                    continue;
                }
                $q['line'] = $line;
                $this->factory->tenant(self::TABLE, $ctx)->update((string) $r['id'], ['quality' => json_encode($q, JSON_THROW_ON_ERROR), 'q_mos' => $line['mos_x100']] + self::graded($q, (string) $r['reason']));
                ++$n;
            }
        }

        return $n;
    }

    /**
     * Totals for the calls that match. The condition must name the organization.
     *
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    public function report(string $where, array $params, int $calls): array
    {
        $from = ' FROM ' . self::TABLE . $where;
        $avg = [];
        foreach (['reply', 'first', 'stt', 'llm', 'tts', 'rtt', 'jitter', 'mos'] as $c) {
            $avg[] = "AVG(q_{$c}) AS {$c}";
        }
        $a = $this->db->selectOne('SELECT ' . implode(', ', $avg) . ', COUNT(q_reply) AS measured, SUM(CASE WHEN q_pauses > 0 THEN 1 ELSE 0 END) AS broken' . $from, $params) ?? [];
        $num = static fn (mixed $v): ?int => $v !== null ? (int) round((float) $v) : null;
        $grades = array_fill_keys(self::GRADES, 0);
        foreach ($this->db->select('SELECT q_grade, COUNT(*) AS n' . $from . ' AND q_grade IS NOT NULL GROUP BY q_grade', $params) as $r) {
            if (isset($grades[$r['q_grade']])) {
                $grades[$r['q_grade']] = (int) $r['n'];
            }
        }
        $measured = (int) ($a['measured'] ?? 0);
        $p95 = null;
        if ($measured > 0) {
            $at = (int) ceil($measured * 0.95) - 1;
            $p95 = $num($this->db->selectOne('SELECT q_reply' . $from . ' AND q_reply IS NOT NULL ORDER BY q_reply LIMIT 1 OFFSET ' . $at, $params)['q_reply'] ?? null);
        }
        $issues = [];
        foreach ($this->db->select('SELECT q_issues, COUNT(*) AS n' . $from . ' AND q_issues IS NOT NULL GROUP BY q_issues', $params) as $r) {
            foreach (explode(',', (string) $r['q_issues']) as $issue) {
                $issues[$issue] = ($issues[$issue] ?? 0) + (int) $r['n'];
            }
        }
        arsort($issues);
        $byDay = [];
        foreach ($this->db->select('SELECT SUBSTR(prepared_at, 1, 10) AS d, AVG(q_reply) AS reply' . $from . ' AND q_reply IS NOT NULL GROUP BY SUBSTR(prepared_at, 1, 10)', $params) as $r) {
            $byDay[(string) $r['d']] = $num($r['reply']);
        }
        $rows = [];
        foreach ($this->db->select(
            'SELECT agent_id, vendor, vendor_model, MAX(agent_name) AS agent_name, COUNT(*) AS n, AVG(q_reply) AS reply, AVG(q_first) AS first, AVG(q_mos) AS mos, SUM(CASE WHEN q_grade IS NOT NULL THEN 1 ELSE 0 END) AS graded, SUM(CASE WHEN q_grade = \'good\' THEN 1 ELSE 0 END) AS good' . $from . " AND vendor <> ''" . ' GROUP BY agent_id, vendor, vendor_model ORDER BY n DESC LIMIT 20',
            $params,
        ) as $r) {
            $rows[] = [
                'agent' => (string) $r['agent_name'],
                'vendor' => (string) $r['vendor'],
                'model' => (string) $r['vendor_model'],
                'calls' => (int) $r['n'],
                'reply' => $num($r['reply']),
                'first' => $num($r['first']),
                'mos' => $num($r['mos']),
                'good_pct' => (int) $r['graded'] > 0 ? (int) round((int) $r['good'] * 100 / (int) $r['graded']) : null,
            ];
        }

        return [
            'calls' => $calls,
            'graded' => array_sum($grades),
            'grades' => $grades,
            'reply' => $num($a['reply'] ?? null),
            'reply_p95' => $p95,
            'first' => $num($a['first'] ?? null),
            'parts' => ['stt' => $num($a['stt'] ?? null), 'llm' => $num($a['llm'] ?? null), 'tts' => $num($a['tts'] ?? null)],
            'rtt' => $num($a['rtt'] ?? null),
            'jitter' => $num($a['jitter'] ?? null),
            'mos' => $num($a['mos'] ?? null),
            'broken' => (int) ($a['broken'] ?? 0),
            'issues' => array_map(static fn (string $k, int $n): array => ['issue' => $k, 'calls' => $n], array_map('strval', array_keys($issues)), $issues),
            'by_day' => $byDay,
            'rules' => self::rules(),
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $r session row
     * @return array{grade: string, issues: list<string>, reply: int|null}
     */
    public static function short(array $r): array
    {
        return [
            'grade' => (string) ($r['q_grade'] ?? ''),
            'issues' => array_values(array_filter(explode(',', (string) ($r['q_issues'] ?? '')))),
            'reply' => isset($r['q_reply']) ? (int) $r['q_reply'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $r session row
     * @return array<string, mixed>|null
     */
    public static function details(array $r): ?array
    {
        $q = json_decode((string) ($r['quality'] ?? ''), true);

        return is_array($q) ? $q + ['vendor' => (string) $r['vendor'], 'model' => (string) $r['vendor_model'], 'rules' => self::rules()] : null;
    }

    /** @param array<string, mixed> $r session row */
    public static function line(array $r): string
    {
        if ((string) ($r['q_grade'] ?? '') === '') {
            return '';
        }

        return 'AI quality: ' . ucfirst((string) $r['q_grade'])
            . (isset($r['q_reply']) ? ' · average reply ' . number_format((int) $r['q_reply'] / 1000, 1) . ' s' : '')
            . (isset($r['q_mos']) ? ' · line MOS ' . number_format((int) $r['q_mos'] / 100, 2) : '');
    }
}
