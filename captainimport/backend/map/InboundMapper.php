<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class InboundMapper
{
    public function __construct(
        private readonly DestinationTranslator $destinations,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @param list<array<string, mixed>> $blacklist
     * @param list<array<string, mixed>> $cidlookup
     * @param array<string, mixed> $context
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $routes, array $blacklist, array $cidlookup, array $context = []): array
    {
        $items = [];
        $n = 0;
        foreach ($blacklist as $row) {
            $raw = trim((string) ($row['number'] ?? $row['cid'] ?? ''));
            // The block list also stores two settings next to the numbers: "dest" (where blocked callers go) and
            // "blocked" (also block callers with no number). Neither is a number.
            if (strtolower($raw) === 'dest') {
                continue;
            }
            if (strtolower($raw) === 'blocked') {
                $on = trim((string) ($row['description'] ?? $row['value'] ?? '1'));
                if ($on !== '' && $on !== '0') {
                    $items[] = $this->item('inbound_route', 'blocked:anonymous', [
                        'source_id' => 'blocked:anonymous',
                        'name' => 'Block callers with no number',
                        'did' => '',
                        'cid' => '',
                        'blocked_caller' => true,
                    ], 'skip', [['severity' => 'warning', 'code' => 'block_anonymous_setting', 'field' => 'cid']]);
                }
                continue;
            }
            $number = preg_replace('/[^0-9+*#]/', '', $raw) ?? '';
            if ($raw !== '' && $number === '') {
                $items[] = $this->item('inbound_route', 'blocked:text:' . md5($raw), [
                    'source_id' => 'blocked:text:' . md5($raw),
                    'name' => 'Blocked caller',
                    'did' => '',
                    'cid' => '',
                    'blocked_caller' => true,
                    'blocked_value' => $raw,
                ], 'skip', [[
                    'severity' => 'blocker',
                    'code' => 'blocked_caller_non_numeric',
                    'field' => 'cid',
                    'message_params' => ['value' => $raw],
                    'suggestion' => [
                        'text' => 'Use anonymous-caller handling, or skip this row.',
                        'choices' => ['anonymous', 'skip'],
                    ],
                ]]);
                continue;
            }
            if ($number === '') {
                continue;
            }
            $n++;
            $busy = strtolower(trim((string) ($row['dest'] ?? $row['goto'] ?? ''))) === 'busy';
            $items[] = $this->item('inbound_route', 'blocked:' . $number, [
                'source_id' => 'blocked:' . $number,
                'name' => 'Blocked ' . $number,
                'did' => '',
                'cid' => $number,
                'cid_priority' => true,
                'priority' => $n,
                'destination_type' => $busy ? 'busy' : 'hangup',
                'destination_arg' => '',
                'record' => 'inherit',
                'enabled' => true,
                'blocked_caller' => true,
            ], 'new', [[
                'severity' => 'info',
                'code' => 'blocked_caller',
                'field' => 'cid',
                'suggestion' => ['text' => 'One inbound route hangs up this caller. Turn the row off to skip it.'],
            ]]);
        }
        $bands = ['specific' => [], 'did' => [], 'any' => []];
        foreach ($routes as $row) {
            $did = trim((string) ($row['extension'] ?? $row['did'] ?? ''));
            $cid = trim((string) ($row['cidnum'] ?? $row['cid'] ?? ''));
            if ($did !== '' && $cid !== '') {
                $bands['specific'][] = $row;
            } elseif ($did !== '') {
                $bands['did'][] = $row;
            } else {
                $bands['any'][] = $row;
            }
        }
        $base = ['specific' => 100, 'did' => 200, 'any' => 300];
        foreach ($bands as $band => $rows) {
            $i = 0;
            foreach ($rows as $row) {
                $i++;
                $item = $this->route($row, $base[$band] + $i, $context);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }
        foreach ($cidlookup as $row) {
            $id = trim((string) ($row['id'] ?? $row['cidlookup_id'] ?? ''));
            $name = trim((string) ($row['description'] ?? $row['name'] ?? $id));
            $items[] = $this->item('inbound_route', 'cidlookup:' . ($id !== '' ? $id : $name), [
                'source_id' => 'cidlookup:' . ($id !== '' ? $id : $name),
                'name' => $name !== '' ? $name : 'Caller lookup',
            ], 'skip', [[
                'severity' => 'info',
                'code' => 'cidlookup_report',
                'field' => 'source',
                'message_params' => ['name' => $name],
            ]]);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function route(array $row, int $priority, array $context): ?array
    {
        $id = trim((string) ($row['id'] ?? $row['cidnum'] ?? $row['extension'] ?? ''));
        $did = trim((string) ($row['extension'] ?? ''));
        $cid = trim((string) ($row['cidnum'] ?? ''));
        if ($id === '') {
            $id = ($did !== '' ? $did : 'any') . ':' . $cid;
        }
        $name = trim((string) ($row['description'] ?? ''));
        if ($name === '') {
            $name = $did !== '' ? $did : 'Any number';
        }
        $dest = $this->destinations->translate((string) ($row['destination'] ?? ''), $context);
        $fields = $this->destinations->fields($dest);
        $issues = $dest['issues'];
        foreach (['privacyman', 'alertinfo', 'ringing', 'delay_answer', 'mohclass', 'fanswer', 'reversal'] as $option) {
            $value = trim((string) ($row[$option] ?? ''));
            if ($value !== '' && !in_array(strtolower($value), ['0', 'none', 'default', 'off'], true)) {
                $issues[] = ['severity' => 'info', 'code' => 'inbound_option', 'field' => $option];
            }
        }
        $prefix = trim((string) ($row['grppre'] ?? ''));
        if ($prefix !== '') {
            $issues[] = [
                'severity' => 'info',
                'code' => 'grppre',
                'field' => 'grppre',
                'message_params' => ['prefix' => $prefix],
                'suggestion' => ['text' => 'Put this prefix on the ring group or queue when this is the only route to it.'],
            ];
        }
        $record = strtolower(trim((string) ($row['rvolume'] ?? '')));
        $rec = match (true) {
            $this->truthy($row['recording'] ?? $row['callrecording'] ?? null) => 'yes',
            default => 'inherit',
        };
        unset($record);
        $payload = [
            'source_id' => 'inbound:' . $id,
            'name' => $name,
            'did' => $did,
            'cid' => $cid,
            'cid_priority' => $this->truthy($row['pricid'] ?? false),
            'priority' => $priority,
            'record' => $rec,
            'enabled' => empty($fields['dest_deferred']),
        ];
        $payload = array_merge($payload, $fields);

        return $this->item('inbound_route', 'inbound:' . $id, $payload, !empty($dest['blocked']) ? 'blocked' : 'new', $issues);
    }

    private function truthy(mixed $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'on', 'true', 'force'], true);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $kind, string $key, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => $kind,
            'natural_key' => $key,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
