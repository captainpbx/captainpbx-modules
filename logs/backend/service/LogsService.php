<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Logs\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Ops\StackLogAccess;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class LogsService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly StackLogAccess $stackLogs,
    ) {
    }

    /** @return list<array{id: string, label: string}> */
    public function sources(): array
    {
        $this->requirePlatform();

        return $this->stackLogs->sources();
    }

    /**
     * @return array{source: string, lines: list<string>, units: list<string>, files: list<string>, via: string}
     */
    public function tail(string $source, int $lines = 200, string $query = ''): array
    {
        $this->requirePlatform();

        return $this->stackLogs->tail($source, $lines, $query);
    }

    /**
     * @return array{filename: string, content: string, via: string}
     */
    public function download(string $source, int $lines = 5000): array
    {
        $this->requirePlatform();
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            $this->authorizer->authorize($identity, 'logs.admin');
        }

        return $this->stackLogs->download($source, $lines);
    }

    /**
     * @return array{events: list<array<string, mixed>>, total: int}
     */
    public function activity(int $limit = 100, string $category = '', string $q = ''): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'logs.read');
        $ctx = $this->current->requireTenant();
        $limit = max(1, min(500, $limit));
        $predicates = [];
        if ($category !== '') {
            $predicates[] = ['category', '=', $category];
        }
        $rows = $this->factory->tenant('logs_activity_events', $ctx)->filter($predicates, 'occurred_at', 'DESC', $limit);
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_values(array_filter(
                $rows,
                static fn (array $r): bool => str_contains(mb_strtolower((string) ($r['message'] ?? '')), $needle),
            ));
        }
        $events = array_map(fn (array $r): array => $this->hydrateActivity($r), $rows);

        return ['events' => $events, 'total' => count($events)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function recordActivity(array $payload, ?TenantContext $ctx = null): array
    {
        $ctx ??= $this->current->requireTenant();
        $message = trim((string) ($payload['message'] ?? ''));
        if ($message === '') {
            throw new ValidationException(['message' => ['required']]);
        }
        $level = strtolower(trim((string) ($payload['level'] ?? 'info')));
        if (!in_array($level, ['debug', 'info', 'notice', 'warning', 'error'], true)) {
            $level = 'info';
        }
        $category = strtolower(trim((string) ($payload['category'] ?? 'app')));
        if ($category === '' || strlen($category) > 32) {
            $category = 'app';
        }
        $id = $this->factory->tenant('logs_activity_events', $ctx)->insert([
            'level' => $level,
            'category' => $category,
            'message' => mb_substr($message, 0, 512),
            'uniqueid' => $this->nullableString($payload['uniqueid'] ?? null, 128),
            'linkedid' => $this->nullableString($payload['linkedid'] ?? null, 128),
            'extension' => $this->nullableString($payload['extension'] ?? null, 64),
            'context_json' => isset($payload['context']) && is_array($payload['context'])
                ? json_encode($payload['context'], JSON_THROW_ON_ERROR)
                : null,
            'occurred_at' => (string) ($payload['occurred_at'] ?? gmdate('Y-m-d H:i:s.u')),
        ]);

        return $this->hydrateActivity($this->factory->tenant('logs_activity_events', $ctx)->find($id) ?? ['id' => $id]);
    }

    /**
     * @return array{items: list<array<string, mixed>>, query: array<string, string>}
     */
    public function trace(string $uniqueid = '', string $linkedid = '', string $q = ''): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'logs.read');
        $ctx = $this->current->requireTenant();
        $uniqueid = trim($uniqueid);
        $linkedid = trim($linkedid);
        $q = trim($q);

        if ($uniqueid === '' && $linkedid === '') {
            if ($q !== '') {
                $probe = $q;
                $byLink = $this->factory->tenant('cdr_records', $ctx)->filter([['linkedid', '=', $probe]], 'start_at', 'DESC', 5);
                if ($byLink !== []) {
                    $linkedid = $probe;
                } else {
                    $byUid = $this->factory->tenant('cdr_records', $ctx)->filter([['uniqueid', '=', $probe]], 'start_at', 'DESC', 5);
                    if ($byUid !== []) {
                        $uniqueid = $probe;
                    } else {
                        $linkedid = $probe;
                        $uniqueid = $probe;
                    }
                }
            } else {
                $recent = $this->factory->tenant('cdr_records', $ctx)->filter([], 'start_at', 'DESC', 15);
                $items = [];
                foreach ($recent as $row) {
                    $items[] = [
                        'kind' => 'cdr',
                        'at' => (string) ($row['start_at'] ?? ''),
                        'title' => sprintf(
                            '%s → %s (%s)',
                            (string) ($row['source'] ?? '?'),
                            (string) ($row['destination'] ?? '?'),
                            (string) ($row['disposition'] ?? ''),
                        ),
                        'detail' => [
                            'uniqueid' => (string) ($row['uniqueid'] ?? ''),
                            'linkedid' => (string) ($row['linkedid'] ?? ''),
                            'duration' => $row['duration'] ?? null,
                        ],
                    ];
                }

                return [
                    'items' => $items,
                    'query' => ['uniqueid' => '', 'linkedid' => '', 'q' => ''],
                ];
            }
        }

        $items = [];
        $seenCdr = [];
        $cdrQueries = [];
        if ($linkedid !== '') {
            $cdrQueries[] = [['linkedid', '=', $linkedid]];
        }
        if ($uniqueid !== '') {
            $cdrQueries[] = [['uniqueid', '=', $uniqueid]];
        }
        foreach ($cdrQueries as $cdrPred) {
            foreach ($this->factory->tenant('cdr_records', $ctx)->filter($cdrPred, 'start_at', 'DESC', 20) as $row) {
                $key = (string) ($row['id'] ?? $row['linkedid'] ?? '');
                if (isset($seenCdr[$key])) {
                    continue;
                }
                $seenCdr[$key] = true;
                $items[] = [
                    'kind' => 'cdr',
                    'at' => (string) ($row['start_at'] ?? ''),
                    'title' => sprintf(
                        'CDR %s → %s · %s',
                        (string) ($row['source'] ?? '?'),
                        (string) ($row['destination'] ?? '?'),
                        (string) ($row['disposition'] ?? ''),
                    ),
                    'detail' => [
                        'uniqueid' => (string) ($row['uniqueid'] ?? ''),
                        'linkedid' => (string) ($row['linkedid'] ?? ''),
                        'billsec' => $row['billsec'] ?? null,
                        'hangup_cause' => $row['hangup_cause'] ?? null,
                    ],
                ];
                if ($linkedid === '' && is_string($row['linkedid'] ?? null) && (string) $row['linkedid'] !== '') {
                    $linkedid = (string) $row['linkedid'];
                }
            }
        }

        $eventPred = [];
        if ($linkedid !== '') {
            $eventPred[] = ['linkedid', '=', $linkedid];
        }
        if ($eventPred !== []) {
            foreach ($this->factory->tenant('cdr_events', $ctx)->filter($eventPred, 'occurred_at', 'ASC', 200) as $row) {
                $items[] = [
                    'kind' => 'cdr_event',
                    'at' => (string) ($row['occurred_at'] ?? ''),
                    'title' => (string) ($row['type'] ?? 'event'),
                    'detail' => [
                        'source' => (string) ($row['source'] ?? ''),
                        'linkedid' => (string) ($row['linkedid'] ?? ''),
                        'payload' => $row['payload'] ?? null,
                    ],
                ];
            }
        }

        $ivrPred = [];
        if ($linkedid !== '') {
            $ivrPred[] = ['linkedid', '=', $linkedid];
        } elseif ($uniqueid !== '') {
            $ivrPred[] = ['uniqueid', '=', $uniqueid];
        }
        if ($ivrPred !== []) {
            foreach ($this->factory->tenant('ivr_path_events', $ctx)->filter($ivrPred, 'entered_at', 'ASC', 200) as $row) {
                $items[] = [
                    'kind' => 'ivr',
                    'at' => (string) ($row['entered_at'] ?? ''),
                    'title' => sprintf(
                        'IVR %s · %s',
                        (string) ($row['node_label'] ?? $row['node_kind'] ?? 'step'),
                        (string) ($row['outcome'] ?? ''),
                    ),
                    'detail' => [
                        'input' => $row['input'] ?? null,
                        'node_kind' => $row['node_kind'] ?? null,
                        'dest_type' => $row['dest_type'] ?? null,
                        'uniqueid' => $row['uniqueid'] ?? null,
                        'linkedid' => $row['linkedid'] ?? null,
                    ],
                ];
            }
        }

        $actPred = [];
        if ($linkedid !== '') {
            $actPred[] = ['linkedid', '=', $linkedid];
        } elseif ($uniqueid !== '') {
            $actPred[] = ['uniqueid', '=', $uniqueid];
        }
        if ($actPred !== []) {
            foreach ($this->factory->tenant('logs_activity_events', $ctx)->filter($actPred, 'occurred_at', 'ASC', 200) as $row) {
                $items[] = [
                    'kind' => 'activity',
                    'at' => (string) ($row['occurred_at'] ?? ''),
                    'title' => (string) ($row['message'] ?? ''),
                    'detail' => [
                        'level' => $row['level'] ?? null,
                        'category' => $row['category'] ?? null,
                        'extension' => $row['extension'] ?? null,
                    ],
                ];
            }
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        return [
            'items' => $items,
            'query' => [
                'uniqueid' => $uniqueid,
                'linkedid' => $linkedid,
                'q' => $q,
            ],
        ];
    }

    private function requirePlatform(): void
    {
        $identity = $this->session->requireIdentity();
        if (!$identity->isPlatformAdmin) {
            $this->authorizer->authorize($identity, 'logs.platform');
        }
        if ($this->current->context()->isTenant()) {
            throw new AccessDeniedException('logs.platform');
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrateActivity(array $row): array
    {
        unset($row['tenant_id']);
        if (isset($row['context_json']) && is_string($row['context_json']) && $row['context_json'] !== '') {
            try {
                $row['context'] = json_decode($row['context_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $row['context'] = null;
            }
        }
        unset($row['context_json']);

        return $row;
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
