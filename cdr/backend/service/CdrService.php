<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ListPage;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\RecordingLocator;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Telephony\CallNoteProvider;
use CaptainPbx\CaptainCore\Telephony\IvrCallPath;
use CaptainPbx\CaptainCore\Telephony\RecentCallList;
use CaptainPbx\CaptainCore\Telephony\CallRecordScope;
use CaptainPbx\CaptainCore\Events\CelNormalizer;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class CdrService implements RecentCallList
{
    private const MISSED = ['NO ANSWER', 'BUSY', 'CANCEL', 'FAILED'];
    private const SEARCH_COLS = ['source', 'destination', 'original_destination', 'did', 'linkedid'];
    private const EXPORT_CAP = 50000;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly Connection $connection,
        private readonly IvrCallPath $ivrPath,
        private readonly CallRecordScope $callScope,
        private readonly TenantMediaPaths $media,
        private readonly RecordingLocator $recordings,
        /** @var iterable<CallNoteProvider> */
        #[AutowireIterator('captain.call_note_provider')]
        private readonly iterable $notes = [],
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 5): array
    {
        $page = $this->calls([
            'page' => 1,
            'per_page' => max(1, min(25, $limit)),
            'include_total' => 0,
        ]);

        return $page['items'];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public function records(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $page = $this->calls($query);

        return $page['items'];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int|null, page: int, per_page: int, page_count: int|null, has_more: bool, offset_capped: bool}
     */
    public function calls(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $this->reconcileQosFromEvents();
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        $includeTotal = ListPage::flag($query['include_total'] ?? false);

        return $this->callsFromSql($query, $window['page'], $perPage, $window['offset'], $includeTotal, $window['capped']);
    }

    /**
     * @return array<string, mixed>
     */
    public function call(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $this->reconcileQosFromEvents();
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('cdr_records', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Call not found');
        }
        $this->assertOwnCall($row);

        return $this->publicCall($row);
    }

    /**
     * @return array{path: string, filename: string, mime: string}
     */
    public function recordingFile(string $id): array
    {
        $this->call($id);
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('cdr_records', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Call not found');
        }
        $linked = (string) ($row['linkedid'] ?? '');
        $ref = $linked !== '' ? $this->recordings->locate($ctx->tenantId(), $linked) : null;
        if ($ref !== null && $ref->playable() && $ref->localPath !== null && is_file($ref->localPath)) {
            return [
                'path' => $ref->localPath,
                'filename' => basename($ref->localPath),
                'mime' => 'audio/wav',
            ];
        }
        $relative = ltrim(str_replace(['..', "\0"], '', trim((string) ($row['recording_relative'] ?? ''))), '/');
        if ($relative === '') {
            throw new NotFoundException('Recording not found');
        }
        $base = $this->media->recordingsDir($ctx->tenantId());
        $full = $this->media->assertUnder($base, $base . '/' . $relative);
        if (!is_file($full)) {
            throw new NotFoundException('Recording not found');
        }

        return [
            'path' => $full,
            'filename' => basename($full),
            'mime' => 'audio/wav',
        ];
    }

    /**
     * @return array{call: array<string, mixed>, steps: list<array<string, mixed>>}
     */
    public function flow(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $this->reconcileQosFromEvents();
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('cdr_records', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Call not found');
        }
        $this->assertOwnCall($row);
        $linked = (string) $row['linkedid'];
        $events = $this->factory->tenant('cdr_events', $ctx)->filter(
            [['linkedid', '=', $linked]],
            'occurred_at',
            'ASC',
            500,
        );
        $steps = [];
        $linkedids = [$linked => true];
        foreach ($events as $event) {
            $payload = json_decode((string) ($event['payload'] ?? '{}'), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            if (($own = trim((string) ($payload['linkedid'] ?? ''))) !== '') {
                $linkedids[$own] = true;
            }
            $unique = trim((string) ($payload['uniqueid'] ?? ''));
            $origUid = trim((string) ($row['uniqueid'] ?? ''));
            $linkedId = trim((string) ($row['linkedid'] ?? ''));
            $role = 'peer';
            if ($unique === '' || $unique === $origUid || ($origUid === '' && $unique === $linkedId)) {
                $role = 'originator';
            }
            $party = trim((string) ($payload['cid_num'] ?? ''));
            $channel = trim((string) ($payload['channel'] ?? ''));
            $steps[] = [
                'id' => (string) $event['id'],
                'kind' => 'cdr',
                'type' => $this->reportingType((string) $event['type'], $payload),
                'cel_name' => $this->celName($payload, (string) $event['type']),
                'occurred_at' => (string) $event['occurred_at'],
                'label' => $this->humanizeEvent((string) $event['type'], $payload),
                'payload' => $payload,
                'uniqueid' => $unique,
                'channel' => $channel,
                'party' => $party,
                'role' => $role,
            ];
        }
        foreach ($this->ivrPath->stepsForLinkedid($linked) as $ivr) {
            $steps[] = [
                'id' => 'ivr-' . $ivr['seq'] . '-' . $ivr['node_id'],
                'kind' => 'ivr',
                'type' => $ivr['type'],
                'occurred_at' => $ivr['occurred_at'],
                'label' => $ivr['label'],
                'payload' => [
                    'flow_id' => $ivr['flow_id'],
                    'node_id' => $ivr['node_id'],
                    'node_kind' => $ivr['node_kind'],
                    'input' => $ivr['input'],
                    'outcome' => $ivr['outcome'],
                    'goal_reached' => $ivr['goal_reached'],
                    'session_id' => $ivr['session_id'],
                ],
            ];
        }
        foreach ($this->notes as $provider) {
            try {
                foreach ($provider->notes($ctx, array_map(strval(...), array_keys($linkedids))) as $note) {
                    $steps[] = [
                        'id' => 'note-' . $note['id'],
                        'kind' => 'note',
                        'type' => $note['type'],
                        'occurred_at' => $note['occurred_at'],
                        'label' => $note['label'],
                        'payload' => ['text' => $note['text']],
                    ];
                }
            } catch (\Throwable) {
                // Notes are extra; the call details still show.
            }
        }
        usort($steps, static function (array $a, array $b): int {
            return strcmp((string) $a['occurred_at'], (string) $b['occurred_at']);
        });

        return [
            'call' => $this->publicCall($row),
            'steps' => $steps,
            'ivr_report_url' => '/ivr/reports?linkedid=' . rawurlencode($linked),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function summary(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.reports.read');
        $this->reconcileQosFromEvents();
        [$where, $params] = $this->sqlWhere($query);
        $missedList = implode(', ', array_fill(0, count(self::MISSED), '?'));
        $sql = 'SELECT '
            . 'COUNT(*) AS calls, '
            . "SUM(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) AS incoming, "
            . "SUM(CASE WHEN direction = 'outbound' THEN 1 ELSE 0 END) AS outgoing, "
            . "SUM(CASE WHEN direction = 'internal' THEN 1 ELSE 0 END) AS internal, "
            . "SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS answered, "
            . "SUM(CASE WHEN direction = 'inbound' AND disposition IN ($missedList) THEN 1 ELSE 0 END) AS missed, "
            . "SUM(CASE WHEN disposition = 'ANSWERED' AND mos_x100 IS NOT NULL AND mos_x100 < " . CdrQos::POOR_BELOW . " THEN 1 ELSE 0 END) AS poor_quality, "
            . 'COALESCE(SUM(billsec), 0) AS talk_seconds '
            . 'FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '');
        $row = $this->connection->selectOne($sql, [...self::MISSED, ...$params]) ?? [];
        $incoming = (int) ($row['incoming'] ?? 0);
        $outgoing = (int) ($row['outgoing'] ?? 0);
        $internal = (int) ($row['internal'] ?? 0);
        $answered = (int) ($row['answered'] ?? 0);
        $denom = max(1, $incoming + $outgoing + $internal);

        return [
            'incoming' => $incoming,
            'outgoing' => $outgoing,
            'internal' => $internal,
            'missed' => (int) ($row['missed'] ?? 0),
            'answered' => $answered,
            'poor_quality' => (int) ($row['poor_quality'] ?? 0),
            'talk_seconds' => (int) ($row['talk_seconds'] ?? 0),
            'calls' => (int) ($row['calls'] ?? 0),
            'asr' => round($answered / $denom, 4),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function charts(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.reports.read');
        $this->reconcileQosFromEvents();
        [$where, $params] = $this->sqlWhere($query);
        $from = (string) ($query['from'] ?? '');
        $to = (string) ($query['to'] ?? '');
        $spanHours = 24 * 30;
        if ($from !== '' && $to !== '') {
            $a = strtotime($from);
            $b = strtotime($to);
            if ($a !== false && $b !== false && $b >= $a) {
                $spanHours = max(1, (int) ceil(($b - $a) / 3600));
            }
        }
        $hourly = $spanHours <= 48;
        $bucketExpr = $this->bucketExpr($hourly);
        $missedList = implode(', ', array_fill(0, count(self::MISSED), '?'));

        $volumeSql = 'SELECT ' . $bucketExpr . ' AS bucket, '
            . 'COUNT(*) AS calls, '
            . "SUM(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) AS inbound, "
            . "SUM(CASE WHEN direction = 'outbound' THEN 1 ELSE 0 END) AS outbound, "
            . "SUM(CASE WHEN direction = 'internal' THEN 1 ELSE 0 END) AS internal, "
            . "SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS answered, "
            . "SUM(CASE WHEN direction = 'inbound' AND disposition IN ($missedList) THEN 1 ELSE 0 END) AS missed "
            . 'FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' GROUP BY ' . $bucketExpr
            . ' ORDER BY bucket ASC';
        $volumeRows = $this->connection->select($volumeSql, [...self::MISSED, ...$params]);
        $volume = [];
        foreach ($volumeRows as $row) {
            $volume[] = [
                'bucket' => (string) ($row['bucket'] ?? 'unknown'),
                'calls' => (int) ($row['calls'] ?? 0),
                'inbound' => (int) ($row['inbound'] ?? 0),
                'outbound' => (int) ($row['outbound'] ?? 0),
                'internal' => (int) ($row['internal'] ?? 0),
                'answered' => (int) ($row['answered'] ?? 0),
                'missed' => (int) ($row['missed'] ?? 0),
            ];
        }

        $dispSql = 'SELECT COALESCE(disposition, \'UNKNOWN\') AS disposition, COUNT(*) AS calls '
            . 'FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . ' GROUP BY disposition ORDER BY calls DESC';
        $mix = [];
        foreach ($this->connection->select($dispSql, $params) as $row) {
            $mix[] = ['disposition' => (string) $row['disposition'], 'calls' => (int) $row['calls']];
        }

        $didWhere = $where !== '' ? $where . " AND direction = 'inbound' AND did IS NOT NULL AND did != ''" : "direction = 'inbound' AND did IS NOT NULL AND did != ''";
        $didSql = 'SELECT did, COUNT(*) AS calls FROM ' . $this->qi('cdr_records')
            . ' WHERE ' . $didWhere
            . ' GROUP BY did ORDER BY calls DESC LIMIT 10';
        $topDids = [];
        foreach ($this->connection->select($didSql, $params) as $row) {
            $topDids[] = ['did' => (string) $row['did'], 'calls' => (int) $row['calls']];
        }

        return [
            'volume' => $this->fillVolumeBuckets($volume, $from, $to, $hourly),
            'disposition_mix' => $mix,
            'top_dids' => $topDids,
            'grain' => $hourly ? 'hour' : 'day',
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<array{did: string, calls: int}>
     */
    public function filterDids(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $q = $query;
        $q['direction'] = 'inbound';
        unset($q['did']);
        [$where, $params] = $this->sqlWhere($q);
        $extra = "did IS NOT NULL AND did != ''";
        $whereSql = $where !== '' ? $where . ' AND ' . $extra : $extra;
        $sql = 'SELECT did, COUNT(*) AS calls FROM ' . $this->qi('cdr_records')
            . ' WHERE ' . $whereSql
            . ' GROUP BY did ORDER BY calls DESC LIMIT 200';
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $out[] = ['did' => (string) $row['did'], 'calls' => (int) $row['calls']];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function reports(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.reports.read');
        $summary = $this->summary([]);
        $charts = $this->charts([]);

        return [
            'volume_by_day' => $this->volumeByDayLegacy($charts['volume']),
            'by_extension' => $this->partyCounts([]),
            'by_destination' => $this->destinationCounts([]),
            'disposition_mix' => array_column($charts['disposition_mix'], 'calls', 'disposition'),
            'duration' => [
                'total_talk_seconds' => $summary['talk_seconds'],
                'average_talk_seconds' => $summary['answered'] > 0
                    ? (int) round($summary['talk_seconds'] / $summary['answered'])
                    : 0,
                'answered' => $summary['answered'],
                'calls' => $summary['calls'],
            ],
            'summary' => $summary,
            'charts' => $charts,
            'hot_window_only' => [
                'by_extension' => false,
                'by_destination' => false,
                'disposition_mix' => false,
                'duration' => false,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $ctx = $this->current->requireTenant();

        return $this->factory->tenant('cdr_events', $ctx)->filter([], 'occurred_at', 'DESC', 200);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{format: string, filename: string, body: string, content_type: string}
     */
    public function export(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.export');
        $this->reconcileQosFromEvents();
        $format = strtolower(trim((string) ($query['format'] ?? 'csv')));
        if (!in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT * FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . $this->sqlOrder($query)
            . ' LIMIT ' . (self::EXPORT_CAP + 1);
        $rows = $this->connection->select($sql, $params);
        if (count($rows) > self::EXPORT_CAP) {
            throw new ValidationException([
                'export' => ['too_many_rows'],
                'max' => [(string) self::EXPORT_CAP],
            ]);
        }
        $items = array_map(fn (array $row): array => $this->publicCall($row), $rows);
        $stamp = (new \DateTimeImmutable('now'))->format('Ymd_His');
        if ($format === 'json') {
            return [
                'format' => 'json',
                'filename' => 'cdr_export_' . $stamp . '.json',
                'content_type' => 'application/json',
                'body' => json_encode(['calls' => $items, 'count' => count($items)], JSON_PRETTY_PRINT) ?: '{"calls":[]}',
            ];
        }
        $headers = [
            'id', 'linkedid', 'uniqueid', 'direction', 'did', 'source', 'original_destination', 'destination', 'disposition',
            'start_at', 'answer_at', 'end_at', 'ringsec', 'billsec', 'duration', 'mos', 'quality', 'recording_relative',
        ];
        $lines = [implode(',', $headers)];
        foreach ($items as $item) {
            $rec = is_array($item['recording'] ?? null) ? (string) ($item['recording']['relative'] ?? '') : '';
            $lines[] = implode(',', [
                $this->csv((string) $item['id']),
                $this->csv((string) $item['linkedid']),
                $this->csv((string) ($item['uniqueid'] ?? '')),
                $this->csv((string) $item['direction']),
                $this->csv((string) ($item['did'] ?? '')),
                $this->csv((string) $item['source']),
                $this->csv((string) ($item['original_destination'] ?? '')),
                $this->csv((string) $item['destination']),
                $this->csv((string) $item['disposition']),
                $this->csv((string) ($item['start_at'] ?? '')),
                $this->csv((string) ($item['answer_at'] ?? '')),
                $this->csv((string) ($item['end_at'] ?? '')),
                $this->csv((string) $item['ringsec']),
                $this->csv((string) $item['billsec']),
                $this->csv((string) $item['duration']),
                $this->csv($item['mos'] !== null ? (string) $item['mos'] : ''),
                $this->csv((string) ($item['quality'] ?? '')),
                $this->csv($rec),
            ]);
        }

        return [
            'format' => 'csv',
            'filename' => 'cdr_export_' . $stamp . '.csv',
            'content_type' => 'text/csv; charset=UTF-8',
            'body' => implode("\n", $lines) . "\n",
        ];
    }

    public function todayCounts(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'cdr.read');
        $day = (new \DateTimeImmutable('now'))->format('Y-m-d');
        [$where, $params] = $this->sqlWhere(['from' => $day . ' 00:00:00.000000']);
        $sql = 'SELECT COUNT(*) AS calls, '
            . "SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS answered "
            . 'FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '');
        $row = $this->connection->selectOne($sql, $params) ?? [];

        return [
            'calls' => (int) ($row['calls'] ?? 0),
            'answered' => (int) ($row['answered'] ?? 0),
            'day' => $day,
        ];
    }

    private function csv(string $value): string
    {
        if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: list<array{0: string, 1: string, 2: mixed}>, 1: list<string>, 2: string}
     */
    private function queryParts(array $query): array
    {
        $predicates = [];
        if (isset($query['from']) && is_string($query['from']) && $query['from'] !== '') {
            $predicates[] = ['start_at', '>=', $query['from']];
        }
        if (isset($query['to']) && is_string($query['to']) && $query['to'] !== '') {
            $predicates[] = ['start_at', '<=', $query['to']];
        }
        $direction = strtolower(trim((string) ($query['direction'] ?? '')));
        if (in_array($direction, ['inbound', 'outbound', 'internal', 'unknown'], true)) {
            $predicates[] = ['direction', '=', $direction];
        }
        if (isset($query['did']) && is_string($query['did']) && $query['did'] !== '') {
            $predicates[] = ['did', '=', $query['did']];
        }
        $dispositionRaw = trim((string) ($query['disposition'] ?? ''));
        $missedMode = in_array(strtolower($dispositionRaw), ['missed', 'no_answer'], true);
        if ($missedMode) {
            if ($direction === '') {
                $predicates[] = ['direction', '=', 'inbound'];
            }
            $predicates[] = ['disposition', 'IN', self::MISSED];
        } elseif ($dispositionRaw !== '' && strtoupper($dispositionRaw) !== 'ALL') {
            $predicates[] = ['disposition', '=', strtoupper($dispositionRaw)];
        }
        if (isset($query['destination']) && is_string($query['destination']) && $query['destination'] !== '') {
            $predicates[] = ['destination', '=', $query['destination']];
        }
        $needle = str_replace(['%', '_'], '', trim((string) ($query['q'] ?? '')));
        $likeColumns = $needle !== '' ? self::SEARCH_COLS : [];

        return [$predicates, $likeColumns, $needle];
    }

    /**
     * Fail-closed SQL WHERE - tenant_id always from CurrentTenant, never the browser.
     *
     * @param array<string, mixed> $query
     * @return array{0: string, 1: list<mixed>}
     */
    private function sqlWhere(array $query): array
    {
        $tid = $this->current->requireTenant()->tenantId();
        $clauses = [$this->qi('tenant_id') . ' = ?'];
        $params = [$tid];
        [$clauses, $params] = $this->appendOwnParty($clauses, $params);
        [$predicates, $likeColumns, $needle] = $this->queryParts($query);
        foreach ($predicates as $pred) {
            $col = (string) $pred[0];
            $op = (string) $pred[1];
            $value = $pred[2];
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $col)) {
                continue;
            }
            if ($op === 'IN' && is_array($value) && $value !== []) {
                $placeholders = implode(', ', array_fill(0, count($value), '?'));
                $clauses[] = $this->qi($col) . ' IN (' . $placeholders . ')';
                foreach ($value as $item) {
                    $params[] = $item;
                }
                continue;
            }
            if (!in_array($op, ['=', '!=', '<', '>', '<=', '>=', 'LIKE'], true)) {
                continue;
            }
            if ($col === 'start_at') {
                $clauses[] = 'COALESCE(' . $this->qi('start_at') . ', ' . $this->qi('end_at') . ') ' . $op . ' ?';
                $params[] = $value;
                continue;
            }
            $clauses[] = $this->qi($col) . ' ' . $op . ' ?';
            $params[] = $value;
        }
        $quality = strtolower(trim((string) ($query['quality'] ?? '')));
        $mosCol = $this->qi('mos_x100');
        if ($quality === 'poor') {
            $clauses[] = $mosCol . ' IS NOT NULL AND ' . $mosCol . ' < ' . CdrQos::POOR_BELOW;
        } elseif ($quality === 'fair') {
            $clauses[] = $mosCol . ' >= ' . CdrQos::POOR_BELOW . ' AND ' . $mosCol . ' < ' . CdrQos::FAIR_BELOW;
        } elseif ($quality === 'good') {
            $clauses[] = $mosCol . ' >= ' . CdrQos::FAIR_BELOW;
        }
        if ($needle !== '' && $likeColumns !== []) {
            $likes = [];
            $term = '%' . $needle . '%';
            foreach ($likeColumns as $col) {
                $likes[] = $this->qi($col) . ' LIKE ?';
                $params[] = $term;
            }
            $clauses[] = '(' . implode(' OR ', $likes) . ')';
        }

        return [implode(' AND ', $clauses), $params];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function sqlOrder(array $query): string
    {
        $sort = strtolower(trim((string) ($query['sort'] ?? 'start')));
        $dir = strtolower(trim((string) ($query['dir'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';
        $resolved = match ($sort) {
            'talk', 'billsec' => 'billsec',
            'ring', 'ringsec' => 'ringsec',
            'duration' => 'duration',
            'mos', 'quality' => 'mos_x100',
            'from', 'source' => 'source',
            'to', 'destination' => 'destination',
            'did' => 'did',
            'status', 'disposition' => 'disposition',
            'dir', 'direction' => 'direction',
            default => 'start_at',
        };
        $col = $this->qi($resolved);
        $nulls = $resolved === 'mos_x100' ? $col . ' IS NULL, ' : '';

        return ' ORDER BY ' . $nulls . $col . ' ' . $dir
            . ', ' . $this->qi('start_at') . ' DESC, ' . $this->qi('id') . ' DESC';
    }

    private function bucketExpr(bool $hourly): string
    {
        $col = $this->qi('start_at');
        if ($this->connection->driver() === 'sqlite') {
            return $hourly
                ? "strftime('%Y-%m-%d %H:00', {$col})"
                : "strftime('%Y-%m-%d', {$col})";
        }

        return $hourly
            ? "DATE_FORMAT({$col}, '%Y-%m-%d %H:00')"
            : "DATE_FORMAT({$col}, '%Y-%m-%d')";
    }

    /**
     * @param list<array<string, mixed>> $volume
     * @return list<array<string, mixed>>
     */
    private function fillVolumeBuckets(array $volume, string $from, string $to, bool $hourly): array
    {
        $start = strtotime($from);
        $end = strtotime($to);
        if ($start === false || $end === false || $end < $start) {
            return $volume;
        }
        $by = [];
        foreach ($volume as $row) {
            $key = (string) ($row['bucket'] ?? '');
            if ($key !== '') {
                $by[$key] = $row;
            }
        }
        $empty = static function (string $bucket): array {
            return [
                'bucket' => $bucket,
                'calls' => 0,
                'inbound' => 0,
                'outbound' => 0,
                'internal' => 0,
                'answered' => 0,
                'missed' => 0,
            ];
        };
        $out = [];
        if ($hourly) {
            $t = $start - ($start % 3600);
            $guard = 0;
            while ($t <= $end && $guard < 48) {
                $bucket = date('Y-m-d H:00', $t);
                $out[] = $by[$bucket] ?? $empty($bucket);
                $t += 3600;
                ++$guard;
            }

            return $out !== [] ? $out : $volume;
        }
        $day = strtotime(date('Y-m-d', $start));
        $last = strtotime(date('Y-m-d', $end));
        $guard = 0;
        if ($day === false || $last === false) {
            return $volume;
        }
        while ($day <= $last && $guard < 93) {
            $bucket = date('Y-m-d', $day);
            $out[] = $by[$bucket] ?? $empty($bucket);
            $next = strtotime('+1 day', $day);
            if ($next === false) {
                break;
            }
            $day = $next;
            ++$guard;
        }

        return $out !== [] ? $out : $volume;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int|null, page: int, per_page: int, page_count: int|null, has_more: bool, offset_capped: bool}
     */
    private function callsFromSql(
        array $query,
        int $page,
        int $perPage,
        int $offset,
        bool $includeTotal,
        bool $capped,
    ): array {
        [$where, $params] = $this->sqlWhere($query);
        $sql = 'SELECT * FROM ' . $this->qi('cdr_records')
            . ($where !== '' ? ' WHERE ' . $where : '')
            . $this->sqlOrder($query)
            . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . $offset;
        $window = ListPage::slice($this->connection->select($sql, $params), $perPage);
        $counted = null;
        if ($includeTotal) {
            $countSql = 'SELECT COUNT(*) AS c FROM ' . $this->qi('cdr_records')
                . ($where !== '' ? ' WHERE ' . $where : '');
            $counted = (int) (($this->connection->selectOne($countSql, $params)['c'] ?? 0));
        }
        $totals = ListPage::totals($counted, $page, $perPage, count($window['items']), $window['has_more'], $capped);

        return [
            'items' => array_map(fn (array $row): array => $this->publicCall($row), $window['items']),
            'total' => $totals['total'],
            'page' => $page,
            'per_page' => $perPage,
            'page_count' => $totals['page_count'],
            'has_more' => $window['has_more'],
            'offset_capped' => $capped,
        ];
    }

    private function restrictingToOwn(): bool
    {
        return $this->callScope->restrictToOwn($this->session->requireIdentity());
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertOwnCall(array $row): void
    {
        if (!$this->restrictingToOwn()) {
            return;
        }
        $nums = $this->callScope->ownNumbers($this->session->requireIdentity()->id);
        $src = (string) ($row['source'] ?? '');
        $dst = (string) ($row['destination'] ?? '');
        $origDst = (string) ($row['original_destination'] ?? '');
        if ($nums === [] || (!in_array($src, $nums, true) && !in_array($dst, $nums, true) && !in_array($origDst, $nums, true))) {
            throw new NotFoundException('Call not found');
        }
    }

    /**
     * @param list<string> $clauses
     * @param list<mixed> $params
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function appendOwnParty(array $clauses, array $params): array
    {
        if (!$this->restrictingToOwn()) {
            return [$clauses, $params];
        }
        $nums = $this->callScope->ownNumbers($this->session->requireIdentity()->id);
        if ($nums === []) {
            $clauses[] = '1 = 0';

            return [$clauses, $params];
        }
        $placeholders = implode(', ', array_fill(0, count($nums), '?'));
        $clauses[] = '(' . $this->qi('source') . ' IN (' . $placeholders . ') OR '
            . $this->qi('destination') . ' IN (' . $placeholders . ') OR '
            . $this->qi('original_destination') . ' IN (' . $placeholders . '))';
        foreach ($nums as $n) {
            $params[] = $n;
        }
        foreach ($nums as $n) {
            $params[] = $n;
        }
        foreach ($nums as $n) {
            $params[] = $n;
        }

        return [$clauses, $params];
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }

    /** Apply stored CaptainQos MES (0–100) that ingest previously rejected as out-of-range MOS. */
    private function reconcileQosFromEvents(): void
    {
        $ctx = $this->current->requireTenant();
        $tid = $ctx->tenantId();
        $sql = 'SELECT r.id, r.mos_x100, r.rtp_jitter_ms, r.rtp_lost_x100, r.rtp_rtt_ms, e.payload'
            . ' FROM ' . $this->qi('cdr_records') . ' r'
            . ' INNER JOIN ' . $this->qi('cdr_events') . ' e ON e.tenant_id = r.tenant_id'
            . ' AND e.linkedid = r.linkedid AND e.type = ?'
            . ' WHERE r.tenant_id = ? AND r.mos_x100 IS NULL'
            . ' ORDER BY e.occurred_at ASC'
            . ' LIMIT 200';
        $records = $this->factory->tenant('cdr_records', $ctx);
        $seen = [];
        foreach ($this->connection->select($sql, ['call.qos', $tid]) as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $payload = $row['payload'] ?? [];
            if (is_string($payload)) {
                $decoded = json_decode($payload, true);
                $payload = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($payload)) {
                continue;
            }
            $sample = CdrQos::fromPayload($payload);
            if ($sample === null) {
                continue;
            }
            $patch = CdrQos::mergeIntoRow($row, $sample);
            if ($patch === []) {
                continue;
            }
            $records->update($id, $patch);
            $seen[$id] = true;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicCall(array $row): array
    {
        $relative = trim((string) ($row['recording_relative'] ?? ''));
        $hasRec = $relative !== '' || trim((string) ($row['recording_uniqueid'] ?? '')) !== '';
        $recording = null;
        if ($hasRec) {
            $recording = [
                'relative' => $relative,
                'stream_url' => '/api/v1/cdr/calls/' . (string) $row['id'] . '/recording',
                'locked' => false,
            ];
        }
        $mosX100 = isset($row['mos_x100']) && $row['mos_x100'] !== null && (int) $row['mos_x100'] > 0
            ? (int) $row['mos_x100']
            : null;
        $mos = CdrQos::mosFloat($mosX100);
        $band = CdrQos::quality($mosX100);
        $quality = $band === 'unknown' ? null : $band;

        return [
            'id' => (string) $row['id'],
            'uniqueid' => (string) ($row['uniqueid'] ?? ''),
            'linkedid' => (string) ($row['linkedid'] ?? ''),
            'direction' => CdrUserfield::normalizeDirection((string) ($row['direction'] ?? 'unknown')),
            'did' => $row['did'] !== null && (string) $row['did'] !== '' ? (string) $row['did'] : null,
            'source' => (string) ($row['source'] ?? ''),
            'original_destination' => (string) ($row['original_destination'] ?? '') !== ''
                ? (string) $row['original_destination']
                : null,
            'destination' => (string) ($row['destination'] ?? ''),
            'trunk_id' => trim((string) ($row['trunk_id'] ?? '')) !== '' ? (string) $row['trunk_id'] : null,
            'trunk_name' => trim((string) ($row['trunk_name'] ?? '')) !== '' ? (string) $row['trunk_name'] : null,
            'orig_channel' => (string) ($row['orig_channel'] ?? '') !== '' ? (string) $row['orig_channel'] : null,
            'disposition' => (string) ($row['disposition'] ?? ''),
            'hangup_cause' => $row['hangup_cause'] ?? null,
            'start_at' => $row['start_at'] ?? null,
            'answer_at' => $row['answer_at'] ?? null,
            'end_at' => $row['end_at'] ?? null,
            'ringsec' => (int) ($row['ringsec'] ?? 0),
            'billsec' => (int) ($row['billsec'] ?? 0),
            'duration' => (int) ($row['duration'] ?? 0),
            'mos' => $mos,
            'quality' => $quality,
            'rtp_jitter_ms' => isset($row['rtp_jitter_ms']) && $row['rtp_jitter_ms'] !== null ? (int) $row['rtp_jitter_ms'] : null,
            'rtp_lost_pct' => isset($row['rtp_lost_x100']) && $row['rtp_lost_x100'] !== null ? round(((int) $row['rtp_lost_x100']) / 100, 2) : null,
            'rtp_rtt_ms' => isset($row['rtp_rtt_ms']) && $row['rtp_rtt_ms'] !== null ? (int) $row['rtp_rtt_ms'] : null,
            'recording' => $recording,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function reportingType(string $type, array $payload): string
    {
        if ($type !== 'call.cel') {
            return $type;
        }
        $cel = trim((string) ($payload['eventtype'] ?? ''));
        $mapped = $cel !== '' ? CelNormalizer::domainType($cel, $payload) : $type;

        return is_string($mapped) && $mapped !== '' ? $mapped : $type;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function celName(array $payload, string $fallback): string
    {
        $cel = strtoupper(trim((string) ($payload['eventtype'] ?? '')));
        if ($cel !== '') {
            return $cel;
        }
        if (str_starts_with($fallback, 'call.')) {
            return strtoupper(str_replace('_', ' ', substr($fallback, 5)));
        }

        return $fallback;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function qosLabel(array $payload): string
    {
        $mos = CdrQos::mosFloat(CdrQos::parseMos((string) ($payload['mos'] ?? '')));
        if ($mos === null) {
            return 'Quality';
        }

        return 'Quality · MOS ' . number_format($mos, 2);
    }

    /** Text given to CELGenUserEvent; the manager event wraps it in JSON. */
    private function celDetail(string $extra): string
    {
        $json = json_decode($extra, true);
        $text = is_array($json) ? (string) ($json['extra'] ?? '') : $extra;
        $text = trim(str_replace('_', ' ', $text));

        return $text !== '' ? ' · ' . $text : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function humanizeEvent(string $type, array $payload): string
    {
        $resolved = $this->reportingType($type, $payload);
        $cid = trim((string) ($payload['cid_num'] ?? ''));
        $exten = trim((string) ($payload['exten'] ?? ''));
        $app = trim((string) ($payload['appname'] ?? ''));
        $extra = trim((string) ($payload['extra'] ?? ''));
        $digit = trim((string) ($payload['digit'] ?? ''));
        $xfer = trim((string) ($payload['transfer_exten'] ?? ''));
        $space = trim((string) ($payload['parking_space'] ?? ''));
        $retriever = trim((string) ($payload['retriever'] ?? ''));
        $name = trim((string) ($payload['name'] ?? ''));
        $queue = trim((string) ($payload['queue'] ?? ''));
        $party = $cid !== '' ? $cid : '';
        $dest = $exten !== '' && $exten !== 's' ? $exten : '';
        $named = $name !== '' ? $name : ($dest !== '' ? $dest : '');

        return match ($resolved) {
            'call.started' => $dest !== ''
                ? 'Entered' . ' · ' . $dest . ($party !== '' ? ' from ' . $party : '')
                : 'Channel started' . ($party !== '' ? ' · ' . $party : ''),
            'call.channel_end' => 'Channel ended' . ($party !== '' ? ' · ' . $party : ''),
            'call.dial' => 'Dial' . ($dest !== '' ? ' · ' . $dest : ($app !== '' ? ' · ' . $app : '')),
            'call.dial_end' => 'Dial ended' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.app_start' => 'App started' . ($app !== '' ? ' · ' . $app : ''),
            'call.app_end' => 'App ended' . ($app !== '' ? ' · ' . $app : ''),
            'call.answered' => 'Answered' . ($party !== '' ? ' · ' . $party : ''),
            'call.bridged' => 'Bridged',
            'call.unbridged' => 'Left bridge',
            'call.hangup' => 'Hangup' . (!empty($payload['hangup_cause']) ? ' · ' . $payload['hangup_cause'] : ''),
            'call.stream_start' => 'Audio started' . ($extra !== '' ? ' · ' . $extra : ''),
            'call.stream_end' => 'Audio ended',
            'call.parked' => 'Parked' . ($space !== '' ? ' · ' . $space : ($named !== '' ? ' · ' . $named : '')),
            'call.unparked' => 'Unparked' . ($retriever !== '' ? ' · ' . $retriever : ($named !== '' ? ' · ' . $named : '')),
            'call.park_app' => 'Park' . ($space !== '' ? ' · ' . $space : ($named !== '' ? ' · ' . $named : '')),
            'call.park_giveup' => 'Park abandoned' . ($named !== '' ? ' · ' . $named : ''),
            'call.park_timeout' => 'Park timeout' . ($space !== '' ? ' · ' . $space : ($named !== '' ? ' · ' . $named : '')),
            'call.blind_transfer' => 'Blind transfer' . ($xfer !== '' ? ' · ' . $xfer : ($dest !== '' ? ' · ' . $dest : '')),
            'call.attended_transfer' => 'Attended transfer' . ($xfer !== '' ? ' · ' . $xfer : ($dest !== '' ? ' · ' . $dest : '')),
            'call.transfer' => 'Transfer' . ($xfer !== '' ? ' · ' . $xfer : ($dest !== '' ? ' · ' . $dest : '')),
            'call.pickup' => 'Pickup',
            'call.forwarded' => 'Forwarded' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.linked_end' => 'Call complete',
            'call.dtmf' => 'DTMF' . ($digit !== '' ? ' · ' . $digit : ($extra !== '' ? ' · ' . $extra : '')),
            'call.digit_collect' => 'Collecting digits',
            'call.local_optimize' => 'Local optimize',
            'call.ai_start' => 'Talking with AI' . $this->celDetail($extra),
            'call.ai_end' => 'AI finished' . $this->celDetail($extra),
            'call.ai_transfer' => 'AI transfer' . $this->celDetail($extra),
            'call.ai_skipped' => 'AI not used' . $this->celDetail($extra),
            'call.user' => 'User event' . ($extra !== '' ? ' · ' . $extra : ''),
            'call.queue' => 'Queue' . ($queue !== '' ? ' · ' . $queue : ($named !== '' ? ' · ' . $named : '')),
            'call.queue_leave' => 'Left queue' . ($queue !== '' ? ' · ' . $queue : ''),
            'call.queue_abandon' => 'Abandoned queue' . ($queue !== '' ? ' · ' . $queue : ''),
            'call.queue_connect' => 'Queue connected' . ($queue !== '' ? ' · ' . $queue : ''),
            'call.queue_complete' => 'Queue complete' . ($queue !== '' ? ' · ' . $queue : ''),
            'call.queue_end' => 'Left queue application',
            'call.conference' => 'Conference' . ($named !== '' ? ' · ' . $named : ''),
            'call.conference_end' => 'Left conference',
            'call.page' => 'Page' . ($named !== '' ? ' · ' . $named : ''),
            'call.page_end' => 'Page ended',
            'call.busy' => 'Busy' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.congestion' => 'Congestion',
            'call.call_waiting' => 'Call waiting' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.voicemail' => 'Voicemail' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.recording' => 'Recording',
            'call.prompt' => 'Prompt' . ($named !== '' ? ' · ' . $named : ($app !== '' ? ' · ' . $app : '')),
            'call.ringgroup' => 'Ring group' . ($named !== '' ? ' · ' . $named : ($dest !== '' ? ' · ' . $dest : '')),
            'call.ivr' => 'IVR' . (trim((string) ($payload['node_label'] ?? '')) !== ''
                ? ' · ' . trim((string) $payload['node_label'])
                : '') . (trim((string) ($payload['outcome'] ?? '')) !== ''
                ? ' · ' . trim((string) $payload['outcome'])
                : ''),
            'call.qos' => $this->qosLabel($payload),
            'call.hold' => 'Hold',
            'call.unhold' => 'Unhold',
            'call.originate' => 'Originate' . ($dest !== '' ? ' · ' . $dest : ''),
            'call.spy' => 'Listen-in',
            default => $this->celName($payload, $resolved),
        };
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, array{calls: int, answered: int}>
     */
    private function partyCounts(array $query): array
    {
        [$where, $params] = $this->sqlWhere($query);
        $table = $this->qi('cdr_records');
        $src = $this->qi('source');
        $dst = $this->qi('destination');
        $disp = $this->qi('disposition');
        $filter = $where !== '' ? ' WHERE ' . $where : '';
        $sql = 'SELECT party, SUM(calls) AS calls, SUM(answered) AS answered FROM ('
            . 'SELECT ' . $src . ' AS party, 1 AS calls, CASE WHEN ' . $disp . " = 'ANSWERED' THEN 1 ELSE 0 END AS answered"
            . ' FROM ' . $table . $filter
            . ' AND ' . $src . " IS NOT NULL AND " . $src . " != ''"
            . ' UNION ALL '
            . 'SELECT ' . $dst . ' AS party, 1 AS calls, CASE WHEN ' . $disp . " = 'ANSWERED' THEN 1 ELSE 0 END AS answered"
            . ' FROM ' . $table . $filter
            . ' AND ' . $dst . " IS NOT NULL AND " . $dst . " != ''"
            . ' AND ' . $dst . ' != ' . $src
            . ') parties GROUP BY party ORDER BY calls DESC LIMIT 50';
        $out = [];
        foreach ($this->connection->select($sql, [...$params, ...$params]) as $row) {
            $party = trim((string) ($row['party'] ?? ''));
            if ($party === '') {
                continue;
            }
            $out[$party] = [
                'calls' => (int) ($row['calls'] ?? 0),
                'answered' => (int) ($row['answered'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, array{calls: int, answered: int}>
     */
    private function destinationCounts(array $query): array
    {
        [$where, $params] = $this->sqlWhere($query);
        $extra = $this->qi('destination') . " IS NOT NULL AND " . $this->qi('destination') . " != ''";
        $whereSql = $where !== '' ? $where . ' AND ' . $extra : $extra;
        $sql = 'SELECT ' . $this->qi('destination') . ' AS dest, COUNT(*) AS calls, '
            . "SUM(CASE WHEN " . $this->qi('disposition') . " = 'ANSWERED' THEN 1 ELSE 0 END) AS answered"
            . ' FROM ' . $this->qi('cdr_records')
            . ' WHERE ' . $whereSql
            . ' GROUP BY ' . $this->qi('destination')
            . ' ORDER BY calls DESC LIMIT 50';
        $out = [];
        foreach ($this->connection->select($sql, $params) as $row) {
            $dest = trim((string) ($row['dest'] ?? ''));
            if ($dest === '') {
                continue;
            }
            $out[$dest] = [
                'calls' => (int) ($row['calls'] ?? 0),
                'answered' => (int) ($row['answered'] ?? 0),
            ];
        }

        return $out;
    }

    private function volumeByDayLegacy(array $volume): array
    {
        $out = [];
        foreach ($volume as $row) {
            $day = substr((string) ($row['bucket'] ?? ''), 0, 10);
            if ($day === '') {
                continue;
            }
            $calls = (int) ($row['calls'] ?? 0);
            if ($calls === 0) {
                $calls = (int) ($row['inbound'] ?? 0) + (int) ($row['outbound'] ?? 0) + (int) ($row['internal'] ?? 0);
            }
            $out[$day] = [
                'calls' => ($out[$day]['calls'] ?? 0) + $calls,
                'answered' => ($out[$day]['answered'] ?? 0) + (int) ($row['answered'] ?? 0),
            ];
        }

        return $out;
    }
}
