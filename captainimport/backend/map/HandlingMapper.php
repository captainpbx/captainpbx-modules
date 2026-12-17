<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class HandlingMapper
{
    public function __construct(
        private readonly DestinationTranslator $destinations,
    ) {
    }

    /**
     * @param array<string, list<array<string, mixed>>> $tables
     * @param array<string, string> $taken number => owner
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $tables, array $taken = []): array
    {
        $items = [];
        $context = [
            'languages' => $tables['languages'] ?? [],
            'setcid' => $tables['setcid'] ?? [],
            'miscdests' => $tables['miscdests'] ?? [],
            'queues' => $tables['queues_config'] ?? [],
            'music' => $this->musicRefs($tables['music'] ?? []),
            'ivr_entries' => [],
        ];
        foreach ($tables['ivr_entries'] ?? [] as $row) {
            $ivrId = (string) ($row['ivr_id'] ?? '');
            if ($ivrId !== '') {
                $context['ivr_entries'][$ivrId][] = $row;
            }
        }
        foreach ($tables['timegroups_groups'] ?? [] as $row) {
            $item = $this->schedule($row, $tables['timegroups_details'] ?? []);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        foreach ($tables['timeconditions'] ?? [] as $row) {
            $item = $this->profile($row, $context);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        foreach ($tables['daynight'] ?? [] as $row) {
            $id = trim((string) ($row['ext'] ?? $row['id'] ?? ''));
            if ($id !== '') {
                $items[] = $this->item('businesshours_schedule', 'schedule:daynight:' . $id, [
                    'source_id' => 'schedule:daynight:' . $id,
                    'name' => 'Always ' . $id,
                    'intervals' => [[
                        'time_start' => '00:00',
                        'time_finish' => '23:59',
                        'weekday_start' => 'mon',
                        'weekday_finish' => 'sun',
                    ]],
                ], 'new', []);
            }
            $item = $this->daynight($row, $context);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        foreach ($tables['ringgroups'] ?? [] as $row) {
            $item = $this->ring($row, $taken, $context);
            if ($item !== null) {
                $items[] = $item;
                $num = (string) ($item['payload']['extension'] ?? '');
                if ($num !== '' && ($item['status'] ?? '') !== 'skip') {
                    $taken[$num] = 'ringgroup';
                }
            }
        }
        foreach ($tables['queues_config'] ?? [] as $row) {
            $item = $this->queue($row, $tables['queues_details'] ?? [], $tables['astdb'] ?? [], $taken, $context);
            if ($item !== null) {
                $items[] = $item;
                $num = (string) ($item['payload']['number'] ?? '');
                if ($num !== '' && ($item['status'] ?? '') !== 'skip') {
                    $taken[$num] = 'queue';
                }
            }
        }
        $entries = [];
        foreach ($tables['ivr_entries'] ?? [] as $row) {
            $id = (string) ($row['ivr_id'] ?? $row['id'] ?? '');
            if ($id !== '') {
                $entries[$id][] = $row;
            }
        }
        foreach ($tables['ivr_details'] ?? [] as $row) {
            $item = $this->ivr($row, $entries, $context);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        foreach ($tables['meetme'] ?? [] as $row) {
            $item = $this->conference($row, $taken);
            if ($item !== null) {
                $items[] = $item;
                $num = (string) ($item['payload']['number'] ?? '');
                if ($num !== '') {
                    $taken[$num] = 'conference';
                }
            }
        }
        $pageMembers = [];
        foreach ($tables['paging_groups'] ?? [] as $row) {
            $id = (string) ($row['page_number'] ?? $row['page_group'] ?? $row['id'] ?? '');
            $ext = trim((string) ($row['ext'] ?? $row['extension'] ?? ''));
            if ($id !== '' && $ext !== '') {
                $pageMembers[$id][] = $ext;
            }
        }
        foreach ($tables['paging_config'] ?? [] as $row) {
            $item = $this->page($row, $pageMembers, $taken);
            if ($item !== null) {
                $items[] = $item;
                $num = (string) ($item['payload']['extension'] ?? '');
                if ($num !== '') {
                    $taken[$num] = 'page';
                }
            }
        }
        $parking = $this->parking($tables['parkplus'] ?? [], $context);
        if ($parking !== []) {
            $items = array_merge($items, $parking);
        }
        foreach ($tables['featurecodes'] ?? [] as $row) {
            $item = $this->feature($row, $taken);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        foreach ($tables['outbound_routes'] ?? [] as $row) {
            foreach ($this->timeRoute($row, $tables['timeconditions'] ?? []) as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $details
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function schedule(array $row, array $details): ?array
    {
        $id = $this->id($row, 'id');
        if ($id === '') {
            return null;
        }
        $intervals = [];
        foreach ($details as $detail) {
            $gid = (string) ($detail['timegroupid'] ?? $detail['timegroup_id'] ?? $detail['id'] ?? '');
            if ($gid !== $id) {
                continue;
            }
            $parsed = $this->interval((string) ($detail['time'] ?? $detail['timespec'] ?? ''));
            if ($parsed !== null) {
                $intervals[] = $parsed;
            }
        }
        if ($intervals === []) {
            $intervals[] = [
                'time_start' => '09:00',
                'time_finish' => '17:00',
                'weekday_start' => 'mon',
                'weekday_finish' => 'fri',
            ];
        }
        $name = $this->text($row, 'description', 'name');
        if ($name === '') {
            $name = 'Hours ' . $id;
        }

        return $this->item('businesshours_schedule', 'schedule:' . $id, [
            'source_id' => 'schedule:' . $id,
            'name' => $name,
            'intervals' => $intervals,
        ], 'new', []);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function profile(array $row, array $context): ?array
    {
        $id = $this->id($row, 'timeconditions_id');
        if ($id === '') {
            return null;
        }
        $mode = strtolower(trim((string) ($row['mode'] ?? '')));
        $calendar = trim((string) ($row['calendar_id'] ?? $row['calendar_group_id'] ?? ''));
        if ($mode === 'calendar' || ($calendar !== '' && !$this->set($row['time'] ?? $row['timegroupid'] ?? $row['time_group_id'] ?? null))) {
            return $this->item('businesshours_profile', 'profile:' . $id, [
                'source_id' => 'profile:' . $id,
                'name' => $this->named($row, 'displayname', 'Hours ' . $id),
            ], 'skip', [[
                'severity' => 'info',
                'code' => 'calendar_mode',
                'field' => 'schedule',
                'suggestion' => ['text' => 'Convert weekly events to intervals. One-off holidays need a holiday schedule or a manual entry.'],
            ]]);
        }
        $group = trim((string) ($row['time'] ?? $row['timegroupid'] ?? $row['time_group_id'] ?? ''));
        $name = $this->named($row, 'displayname', 'Hours ' . $id);
        $payload = [
            'source_id' => 'profile:' . $id,
            'name' => $name,
            'schedule_ref' => $group !== '' ? 'schedule:' . $group : '',
            'timezone' => trim((string) ($row['timezone'] ?? '')),
            'code' => $this->code($row['fcc_password'] ?? ''),
        ];
        $issues = [];
        $open = $this->destinations->translate((string) ($row['truegoto'] ?? ''), $context);
        $closed = $this->destinations->translate((string) ($row['falsegoto'] ?? ''), $context);
        $payload = array_merge($payload, $this->destinations->fields($open, 'open_destination'));
        $payload = array_merge($payload, $this->destinations->fields($closed, 'closed_destination'));
        $issues = array_merge($issues, $open['issues'], $closed['issues']);
        $blocked = !empty($open['blocked']) || !empty($closed['blocked']);
        if ($this->deferred($open) || $this->deferred($closed)) {
            $payload['enabled'] = false;
        }

        return $this->item('businesshours_profile', 'profile:' . $id, $payload, $blocked ? 'blocked' : 'new', $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function daynight(array $row, array $context): ?array
    {
        $id = $this->id($row, 'ext');
        if ($id === '') {
            return null;
        }
        $name = $this->named($row, 'displayname', 'Override ' . $id);
        $payload = [
            'source_id' => 'profile:daynight:' . $id,
            'name' => $name,
            'schedule_ref' => 'schedule:daynight:' . $id,
            'timezone' => '',
            'code' => $this->code($row['password'] ?? $row['fcc_password'] ?? ''),
            'override_only' => true,
        ];
        $open = $this->destinations->translate((string) ($row['day'] ?? $row['truegoto'] ?? ''), $context);
        $closed = $this->destinations->translate((string) ($row['night'] ?? $row['falsegoto'] ?? ''), $context);
        $payload = array_merge($payload, $this->destinations->fields($open, 'open_destination'));
        $payload = array_merge($payload, $this->destinations->fields($closed, 'closed_destination'));
        $issues = array_merge($open['issues'], $closed['issues']);
        $blocked = !empty($open['blocked']) || !empty($closed['blocked']);

        return $this->item('businesshours_profile', 'profile:daynight:' . $id, $payload, $blocked ? 'blocked' : 'new', $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $taken
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function ring(array $row, array $taken, array $context): ?array
    {
        $number = trim((string) ($row['grpnum'] ?? $row['extension'] ?? $row['id'] ?? ''));
        if ($number === '' || preg_match('/^[0-9]+$/', $number) !== 1) {
            return null;
        }
        $issues = [];
        $strategy = strtolower(trim((string) ($row['strategy'] ?? 'ringall')));
        $mapped = $strategy;
        if (str_ends_with($strategy, '-prim')) {
            $mapped = substr($strategy, 0, -5);
            $issues[] = ['severity' => 'info', 'code' => 'strategy_nearest', 'field' => 'strategy', 'message_params' => ['from' => $strategy, 'to' => $mapped]];
        }
        if ($mapped === 'random' || !in_array($mapped, ['ringall', 'hunt', 'memoryhunt', 'firstavailable', 'firstnotonphone'], true)) {
            $issues[] = ['severity' => 'info', 'code' => 'strategy_nearest', 'field' => 'strategy', 'message_params' => ['from' => $strategy, 'to' => 'ringall']];
            $mapped = 'ringall';
        }
        $members = [];
        foreach (preg_split('/-/', (string) ($row['grplist'] ?? '')) ?: [] as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_ends_with($token, '#') || preg_match('/^[0-9]{2,8}$/', $token) !== 1) {
                $dial = rtrim($token, '#');
                $issues[] = [
                    'severity' => 'info',
                    'code' => 'external_member',
                    'field' => 'members',
                    'message_params' => ['number' => $dial],
                    'suggestion' => ['text' => 'Add a desk with no phone that always forwards to ' . $dial . ', then add that desk. Or drop this member.'],
                ];
                continue;
            }
            $members[] = 'number:' . $token;
        }
        $payload = [
            'source_id' => 'ringgroup:' . $number,
            'name' => $this->named($row, 'description', 'Ring ' . $number),
            'extension' => $number,
            'strategy' => $mapped,
            'ring_time' => max(5, (int) ($row['grptime'] ?? 20)),
            'cid_prefix' => trim((string) ($row['grppre'] ?? '')),
            'alert_info' => trim((string) ($row['alertinfo'] ?? '')),
            'member_refs' => $members,
            'recording' => $this->recording($row['recording'] ?? 'never'),
            'skip_busy' => $this->truthy($row['cwignore'] ?? false),
        ];
        $ann = trim((string) ($row['annmsg_id'] ?? ''));
        if ($ann !== '' && $ann !== '0') {
            $payload['announcement_ref'] = 'prompt:' . $ann;
        }
        // "Ring" plays ringback; any other value is the music class callers hear while the group rings.
        $music = $this->musicRef((string) ($row['ringing'] ?? ''), $context);
        if ($music !== null) {
            $payload['moh_ref'] = $music;
        }
        $changeCid = strtolower(trim((string) ($row['changecid'] ?? '')));
        if ($changeCid !== '' && $changeCid !== 'default') {
            $issues[] = ['severity' => 'info', 'code' => 'ring_cid_change', 'field' => 'cid_prefix'];
        }
        if ($this->set($row['needsconf'] ?? null) || $this->set($row['remotealert_id'] ?? null) || $this->set($row['toolate_id'] ?? null)) {
            $issues[] = ['severity' => 'info', 'code' => 'ring_option', 'field' => 'options'];
        }
        $dest = $this->destinations->translate((string) ($row['postdest'] ?? ''), $context);
        $payload = array_merge($payload, $this->destinations->fields($dest));
        $issues = array_merge($issues, $dest['issues']);
        $status = !empty($dest['blocked']) ? 'blocked' : 'new';
        $conflict = $this->conflict($number, $taken, 'extension');
        if ($conflict !== null) {
            $issues[] = $conflict;
            $status = 'blocked';
        }

        return $this->item('ringgroup', 'ringgroup:' . $number, $payload, $status, $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $details
     * @param list<array<string, mixed>> $penalties
     * @param array<string, string> $taken
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function queue(array $row, array $details, array $penalties, array $taken, array $context): ?array
    {
        $id = $this->id($row, 'extension');
        $number = trim((string) ($row['extension'] ?? $id));
        if ($number === '' || preg_match('/^[0-9]+$/', $number) !== 1) {
            return null;
        }
        $kv = [];
        foreach ($details as $detail) {
            $qid = (string) ($detail['id'] ?? $detail['queue_id'] ?? '');
            $key = strtolower(trim((string) ($detail['keyword'] ?? '')));
            if ($qid === $id && $key !== '') {
                $kv[$key][] = (string) ($detail['data'] ?? '');
            }
        }
        $issues = [];
        $strategy = strtolower($this->first($kv, 'strategy', 'ringall'));
        if ($strategy === 'rrordered') {
            $issues[] = ['severity' => 'info', 'code' => 'strategy_nearest', 'field' => 'strategy', 'message_params' => ['from' => 'rrordered', 'to' => 'rrmemory']];
            $strategy = 'rrmemory';
        }
        if (!in_array($strategy, ['ringall', 'leastrecent', 'fewestcalls', 'random', 'rrmemory', 'linear', 'wrandom'], true)) {
            $issues[] = ['severity' => 'info', 'code' => 'strategy_nearest', 'field' => 'strategy', 'message_params' => ['from' => $strategy, 'to' => 'ringall']];
            $strategy = 'ringall';
        }
        $members = [];
        foreach ($kv['member'] ?? [] as $raw) {
            if (preg_match('/Local\/([0-9]+)@/i', $raw, $m) === 1) {
                $penalty = 0;
                if (preg_match('/,([0-9]+)\s*$/', $raw, $p) === 1) {
                    $penalty = (int) $p[1];
                }
                $members[] = ['extension_ref' => 'number:' . $m[1], 'mode' => 'static', 'penalty' => $penalty];
            }
        }
        $seenDynamic = [];
        $dynamic = trim((string) ($row['dynmembers'] ?? $this->first($kv, 'dynmembers', '')));
        $dynamicParts = $dynamic === '' ? [] : (preg_split('/[,\\s]+/', $dynamic) ?: []);
        foreach ($dynamicParts as $ext) {
            $ext = trim((string) $ext);
            if (preg_match('/^[0-9]{2,8}$/', $ext) === 1) {
                $seenDynamic[$ext] = true;
                $members[] = ['extension_ref' => 'number:' . $ext, 'mode' => 'dynamic', 'logged_in' => false, 'penalty' => 0];
            }
        }
        foreach ($penalties as $penaltyRow) {
            if ((string) ($penaltyRow['family'] ?? '') !== 'QPENALTY') {
                continue;
            }
            $path = (string) ($penaltyRow['key'] ?? '');
            if (preg_match('/^' . preg_quote($number, '/') . '\\/agents\\/([0-9]+)$/', $path, $agent) !== 1) {
                continue;
            }
            if (isset($seenDynamic[$agent[1]])) {
                continue;
            }
            $seenDynamic[$agent[1]] = true;
            $members[] = [
                'extension_ref' => 'number:' . $agent[1],
                'mode' => 'dynamic',
                'logged_in' => false,
                'penalty' => (int) ($penaltyRow['value'] ?? 0),
            ];
        }
        $payload = [
            'source_id' => 'queue:' . $number,
            'name' => $this->named($row, 'descr', 'Queue ' . $number),
            'number' => $number,
            'strategy' => $strategy,
            'members' => $members,
            // Most queue settings live in the key/value rows; these live on the queue row itself.
            'max_wait' => (int) $this->rowFirst($row, $kv, 'maxwait', '0'),
            'cid_prefix' => trim((string) ($row['grppre'] ?? '')),
            'ring_instead' => $this->truthy($row['ringing'] ?? false),
            'failover_all' => true,
        ];
        foreach (['joinannounce_id' => 'announce_prompt_ref', 'agentannounce_id' => 'agent_announce_prompt_ref'] as $from => $to) {
            $promptId = trim((string) ($row[$from] ?? ''));
            if ($promptId !== '' && $promptId !== '0' && $promptId !== 'none') {
                $payload[$to] = 'prompt:' . $promptId;
            }
        }
        $music = $this->musicRef($this->first($kv, 'music', ''), $context);
        if ($music !== null) {
            $payload['moh_ref'] = $music;
        }
        foreach (['announce-frequency' => [0, 1200], 'min-announce-frequency' => [0, 1200], 'periodic-announce-frequency' => [0, 1200], 'announce-position-limit' => [0, 100], 'announce-round-seconds' => [0, 60], 'autopausedelay' => [0, 300]] as $key => [$lo, $hi]) {
            $value = $this->first($kv, $key, '');
            if ($value !== '' && is_numeric($value)) {
                $payload[str_replace('-', '_', $key)] = max($lo, min($hi, (int) $value));
            }
        }
        $hold = strtolower($this->first($kv, 'announce-holdtime', ''));
        if (in_array($hold, ['yes', 'no', 'once'], true)) {
            $payload['announce_holdtime'] = $hold;
        }
        $position = strtolower($this->first($kv, 'announce-position', ''));
        if (in_array($position, ['yes', 'no', 'limit', 'more'], true)) {
            $payload['announce_position'] = $position;
        }
        foreach (['autopausebusy', 'autopauseunavail'] as $key) {
            $value = $this->first($kv, $key, '');
            if ($value !== '') {
                $payload[$key] = in_array(strtolower($value), ['1', 'yes', 'on', 'true'], true);
            }
        }
        $rec = strtolower($this->first($kv, 'recording', ''));
        if ($rec !== '') {
            $payload['recording'] = in_array($rec, ['always', 'force', 'yes'], true) ? 'always' : ($rec === 'ondemand' ? 'ondemand' : 'never');
        }
        if (trim((string) ($row['alertinfo'] ?? '')) !== '' || $this->truthy($row['callconfirm'] ?? false)) {
            $issues[] = ['severity' => 'info', 'code' => 'queue_option', 'field' => 'options'];
        }
        foreach (['weight', 'timeout', 'retry', 'wrapuptime', 'maxlen', 'joinempty', 'leavewhenempty', 'servicelevel', 'ringinuse', 'autopause', 'timeoutrestart', 'memberdelay', 'reportholdtime', 'penaltymemberslimit'] as $key) {
            $value = $this->first($kv, $key, '');
            if ($value !== '') {
                $flag = in_array($key, ['ringinuse', 'timeoutrestart', 'reportholdtime'], true);
                $payload[str_replace('-', '_', $key)] = $flag
                    ? in_array(strtolower($value), ['1', 'yes', 'on', 'true'], true)
                    : $value;
            }
        }
        $dest = $this->destinations->translate($this->rowFirst($row, $kv, 'dest', ''), $context);
        $fields = $this->destinations->fields($dest);
        $payload['dest_timeout_type'] = $fields['destination_type'] ?? 'hangup';
        $payload['dest_timeout_ref'] = $fields['dest_ref'] ?? '';
        $payload['dest_timeout_deferred'] = !empty($fields['dest_deferred']);
        if (!empty($fields['dest_blocked'])) {
            $payload['dest_blocked'] = true;
            $payload['dest_timeout_type'] = '';
        }
        if (!empty($fields['dest_deferred'])) {
            $payload['enabled'] = false;
        }
        // Break-out menu: callers waiting in the queue press a key from that menu.
        $ivr = $this->rowFirst($row, $kv, 'ivr_id', '');
        if ($ivr !== '' && $ivr !== 'none') {
            $options = array_values(array_filter(
                $context['ivr_entries'][$ivr] ?? [],
                static fn (array $e): bool => preg_match('/^[0-9*#]$/', trim((string) ($e['selection'] ?? ''))) === 1,
            ));
            if (count($options) === 1) {
                $key = $this->destinations->translate((string) ($options[0]['dest'] ?? ''), $context);
                $keyFields = $this->destinations->fields($key);
                $dropped = array_filter($key['issues'], static fn (array $i): bool => ($i['severity'] ?? '') !== 'info');
                if ($dropped === [] && empty($keyFields['dest_blocked'])) {
                    $payload['exit_key'] = trim((string) $options[0]['selection']);
                    $payload['dest_key_type'] = $keyFields['destination_type'] ?? 'hangup';
                    $payload['dest_key_ref'] = $keyFields['dest_ref'] ?? '';
                    $payload['dest_key_deferred'] = !empty($keyFields['dest_deferred']);
                    if (!empty($keyFields['dest_deferred'])) {
                        $payload['enabled'] = false;
                    }
                } else {
                    $issues[] = ['severity' => 'warning', 'code' => 'queue_breakout_dropped', 'field' => 'exit_key'];
                }
            } else {
                $payload['exit_key'] = '#';
                $payload['dest_key_ref'] = 'ivr:src-' . $ivr;
                $payload['dest_key_type'] = 'hangup';
                $payload['dest_key_deferred'] = true;
                $payload['enabled'] = false;
                $issues[] = ['severity' => 'info', 'code' => 'queue_breakout_menu', 'field' => 'exit_key'];
            }
        }
        if ($this->first($kv, 'qregex', '') !== '' || $this->truthy($row['callback'] ?? false)) {
            $issues[] = ['severity' => 'info', 'code' => 'queue_callback', 'field' => 'options'];
        }
        $issues = array_merge($issues, $dest['issues']);
        $status = !empty($payload['dest_blocked']) ? 'blocked' : 'new';
        $conflict = $this->conflict($number, $taken, 'number');
        if ($conflict !== null) {
            $issues[] = $conflict;
            $status = 'blocked';
        }

        return $this->item('queue', 'queue:' . $number, $payload, $status, $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, list<array<string, mixed>>> $entries
     * @param array<string, mixed> $context
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function ivr(array $row, array $entries, array $context): ?array
    {
        $id = $this->id($row, 'id');
        if ($id === '') {
            return null;
        }
        $issues = [];
        $direct = strtolower(trim((string) ($row['directdial'] ?? $row['dircontext'] ?? '')));
        $allowDial = $direct === 'ext-local' || $direct === '1';
        if ($direct !== '' && $direct !== 'ext-local' && $direct !== '0' && $direct !== 'none' && str_contains($direct, 'directory')) {
            $issues[] = ['severity' => 'info', 'code' => 'directdial_directory', 'field' => 'directdial'];
            $allowDial = false;
        }
        $ann = trim((string) ($row['announcement'] ?? $row['announcement_id'] ?? ''));
        $nodes = [
            ['id' => 'play', 'kind' => 'play', 'label' => 'Play', 'config' => ['prompt_ref' => $ann !== '' && $ann !== '0' ? 'prompt:' . $ann : ''], 'canvas_x' => 40, 'canvas_y' => 80],
            ['id' => 'menu', 'kind' => 'menu', 'label' => 'Menu', 'config' => [
                'direct_dial' => $allowDial,
                'timeout_seconds' => max(1, (int) ($row['timeout_time'] ?? 10)),
                'timeout_retries' => max(0, (int) ($row['timeout_loops'] ?? 3)),
                'invalid_retries' => max(0, (int) ($row['invalid_loops'] ?? 3)),
            ], 'canvas_x' => 320, 'canvas_y' => 80],
        ];
        $edges = [['from' => 'play', 'to' => 'menu', 'match' => 'next']];
        $blocked = false;
        $deferred = false;
        $y = 80;
        $hasDigit = false;
        foreach ($entries[$id] ?? [] as $entry) {
            $sel = strtolower(trim((string) ($entry['selection'] ?? '')));
            $match = match ($sel) {
                't' => 'timeout',
                'i' => 'invalid',
                default => $sel,
            };
            if ($match === '' || (preg_match('/^[0-9*#]$/', $match) !== 1 && !in_array($match, ['timeout', 'invalid'], true))) {
                continue;
            }
            if (preg_match('/^[0-9*#]$/', $match) === 1) {
                $hasDigit = true;
            }
            $nodeId = 'd-' . $match;
            $translated = $this->destinations->translate((string) ($entry['dest'] ?? $entry['destination'] ?? ''), $context);
            $issues = array_merge($issues, $translated['issues']);
            if (!empty($translated['blocked'])) {
                $blocked = true;
            }
            $config = [
                'destination_type' => !empty($translated['deferred']) ? 'hangup' : (string) $translated['type'],
                'destination_id' => '',
                'destination_arg' => (string) ($translated['arg'] ?? ''),
                'dest_ref' => !empty($translated['deferred']) ? (string) $translated['ref'] : '',
                'return_to_ivr' => $this->truthy($entry['ivr_ret'] ?? false),
            ];
            if (!empty($translated['blocked'])) {
                $config['destination_type'] = '';
                $config['dest_blocked'] = true;
            }
            if (!empty($translated['deferred'])) {
                $deferred = true;
            }
            $nodes[] = ['id' => $nodeId, 'kind' => 'destination', 'label' => $match, 'config' => $config, 'canvas_x' => 600, 'canvas_y' => $y];
            $edges[] = ['from' => 'menu', 'to' => $nodeId, 'match' => $match];
            $y += 120;
        }
        $this->menuPort($nodes, $edges, $issues, $blocked, $deferred, $y, 'timeout', (string) ($row['timeout_destination'] ?? ''), $row['timeout_ivr_ret'] ?? false, $context);
        $this->menuPort($nodes, $edges, $issues, $blocked, $deferred, $y, 'invalid', (string) ($row['invalid_destination'] ?? ''), $row['invalid_ivr_ret'] ?? false, $context);
        if (!$hasDigit) {
            $nodes[] = ['id' => 'd-0', 'kind' => 'destination', 'label' => '0', 'config' => ['destination_type' => 'hangup'], 'canvas_x' => 600, 'canvas_y' => $y];
            $edges[] = ['from' => 'menu', 'to' => 'd-0', 'match' => '0'];
        }
        foreach (['timeout', 'invalid'] as $port) {
            $present = false;
            foreach ($edges as $edge) {
                if ($edge['match'] === $port) {
                    $present = true;
                }
            }
            if (!$present) {
                $nodes[] = ['id' => 'd-' . $port, 'kind' => 'destination', 'label' => $port, 'config' => ['destination_type' => 'hangup'], 'canvas_x' => 600, 'canvas_y' => $y];
                $edges[] = ['from' => 'menu', 'to' => 'd-' . $port, 'match' => $port];
                $y += 120;
            }
        }
        $payload = [
            'source_id' => 'ivr:src-' . $id,
            'name' => $this->named($row, 'name', 'Menu ' . $id),
            'nodes' => $nodes,
            'edges' => $edges,
            'entry' => 'play',
            'enabled' => !$deferred && !$blocked,
        ];

        return $this->item('ivr', 'ivr:src-' . $id, $payload, $blocked ? 'blocked' : 'new', $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $taken
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function conference(array $row, array $taken): ?array
    {
        $number = preg_replace('/\D/', '', (string) ($row['exten'] ?? $row['conference_id'] ?? $row['id'] ?? '')) ?? '';
        if (strlen($number) < 2) {
            return null;
        }
        $options = (string) ($row['options'] ?? '');
        $users = (int) ($row['users'] ?? 0);
        $payload = [
            'source_id' => 'conference:' . $number,
            'name' => $this->named($row, 'description', 'Conference ' . $number),
            'number' => $number,
            'user_pin' => preg_replace('/\D/', '', (string) ($row['userpin'] ?? $row['user_pin'] ?? '')) ?? '',
            'admin_pin' => preg_replace('/\D/', '', (string) ($row['adminpin'] ?? $row['admin_pin'] ?? '')) ?? '',
            'leader_wait' => str_contains($options, 'w'),
            'quiet' => str_contains($options, 'q'),
            'moh' => str_contains($options, 'M'),
            'record_mix' => str_contains($options, 'r'),
            'end_when_leader_leaves' => str_contains($options, 'x'),
            'announce_user_count' => str_contains($options, 'c'),
            'announce_join_leave' => str_contains($options, 'i'),
            'allow_menu' => str_contains($options, 's') || $options === '',
            'mute_on_join' => str_contains($options, 'm'),
            'max_users' => max(0, min(50, $users)),
            'enabled' => true,
        ];
        $join = trim((string) ($row['joinmsg_id'] ?? ''));
        if ($join !== '' && $join !== '0') {
            $payload['join_prompt_ref'] = 'prompt:' . $join;
        }
        $issues = [];
        $status = 'new';
        $conflict = $this->conflict($number, $taken, 'number');
        if ($conflict !== null) {
            $issues[] = $conflict;
            $status = 'blocked';
        }

        return $this->item('conference', 'conference:' . $number, $payload, $status, $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, list<string>> $members
     * @param array<string, string> $taken
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function page(array $row, array $members, array $taken): ?array
    {
        $number = trim((string) ($row['page_group'] ?? $row['extension'] ?? $row['id'] ?? ''));
        if ($number === '' || preg_match('/^[0-9]+$/', $number) !== 1) {
            return null;
        }
        $busy = strtolower(trim((string) ($row['force_page'] ?? $row['busy'] ?? 'skip')));
        $issues = [];
        if ($busy === '1' || $busy === 'force') {
            $busy = 'force';
        } elseif ($busy === 'whisper') {
            $issues[] = ['severity' => 'info', 'code' => 'strategy_nearest', 'field' => 'busy_mode', 'message_params' => ['from' => 'whisper', 'to' => 'force']];
            $busy = 'force';
        } else {
            $busy = 'skip';
        }
        $refs = [];
        foreach ($members[$number] ?? [] as $ext) {
            if (preg_match('/^[0-9]{2,8}$/', $ext) === 1) {
                $refs[] = 'number:' . $ext;
            }
        }
        $payload = [
            'source_id' => 'page:' . $number,
            'name' => $this->named($row, 'description', 'Page ' . $number),
            'extension' => $number,
            'duplex' => $this->truthy($row['duplex'] ?? false),
            'busy_mode' => $busy,
            'member_refs' => $refs,
            'enabled' => true,
        ];
        $status = 'new';
        $conflict = $this->conflict($number, $taken, 'extension');
        if ($conflict !== null) {
            $issues[] = $conflict;
            $status = 'blocked';
        }

        return $this->item('page', 'page:' . $number, $payload, $status, $issues);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $context
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function parking(array $rows, array $context): array
    {
        if ($rows === []) {
            return [];
        }
        $first = $rows[0];
        $dest = $this->destinations->translate((string) ($first['dest'] ?? $first['comeback'] ?? ''), $context);
        if ($this->truthy($first['comebacktoorigin'] ?? false)) {
            // Calls go back to whoever parked them, so no destination is normal here.
            $dest['issues'] = array_values(array_filter(
                $dest['issues'],
                static fn (array $i): bool => ($i['code'] ?? '') !== 'dest_empty',
            ));
        }
        $start = (int) ($first['parkpos'] ?? $first['slot_start'] ?? 71);
        $count = (int) ($first['numslots'] ?? $first['slot_count'] ?? 8);
        if ($count < 1) {
            $count = 8;
        }
        $payload = [
            'source_id' => 'parking:default',
            'name' => 'Default',
            'merge_default' => true,
            'lot_extension' => trim((string) ($first['parkext'] ?? '70')) ?: '70',
            'slot_start' => $start > 0 ? $start : 71,
            'slot_count' => $count,
            'parking_time' => max(1, (int) ($first['parkingtime'] ?? 90)),
        ];
        $payload = array_merge($payload, $this->destinations->fields($dest));
        $items = [$this->item('parking_lot', 'parking:default', $payload, !empty($dest['blocked']) ? 'blocked' : 'new', array_merge(
            [['severity' => 'info', 'code' => 'parking_merged', 'field' => 'lot']],
            $dest['issues'],
        ))];
        $n = 0;
        foreach ($rows as $row) {
            $n++;
            if ($n === 1) {
                continue;
            }
            $ext = trim((string) ($row['parkext'] ?? ''));
            if ($ext === '') {
                continue;
            }
            $items[] = $this->item('parking_lot', 'parking:' . $ext, [
                'source_id' => 'parking:' . $ext,
                'name' => 'Lot ' . $ext,
                'merge_default' => false,
                'lot_extension' => $ext,
                'slot_start' => (int) ($row['parkpos'] ?? 71),
                'slot_count' => max(1, (int) ($row['numslots'] ?? 8)),
                'parking_time' => max(1, (int) ($row['parkingtime'] ?? 90)),
                'destination_type' => 'hangup',
            ], 'new', []);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $taken
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function feature(array $row, array $taken): ?array
    {
        $custom = trim((string) ($row['customcode'] ?? ''));
        $enabled = !$this->falsey($row['enabled'] ?? '1');
        $default = trim((string) ($row['defaultcode'] ?? ''));
        $customised = ($custom !== '' && $custom !== $default) || !$enabled;
        if (!$customised) {
            return null;
        }
        $name = strtolower(trim((string) ($row['featurename'] ?? $row['feature'] ?? '')));
        $module = strtolower(trim((string) ($row['modulename'] ?? '')));
        $id = $this->featureId($module, $name);
        $pattern = $custom !== '' ? $custom : $default;
        if (in_array($pattern, ['*1', '*2', '*3', '##'], true)) {
            return $this->item('feature_code', 'feature:incall:' . $name, [
                'source_id' => 'feature:incall:' . $name,
                'pattern' => $pattern,
            ], 'skip', [['severity' => 'info', 'code' => 'feature_incall', 'field' => 'pattern']]);
        }
        if ($id === null) {
            return $this->item('feature_code', 'feature:unknown:' . $module . ':' . $name, [
                'source_id' => 'feature:unknown:' . $module . ':' . $name,
                'pattern' => $pattern,
            ], 'skip', [['severity' => 'info', 'code' => 'feature_unknown', 'field' => 'feature']]);
        }
        $issues = [];
        $status = 'new';
        $digits = ltrim($pattern, '*#');
        if ($digits !== '' && isset($taken[$digits])) {
            $issues[] = $this->conflict($digits, $taken, 'pattern') ?? [
                'severity' => 'blocker',
                'code' => 'feature_conflict',
                'field' => 'pattern',
            ];
            $issues[count($issues) - 1]['code'] = 'feature_conflict';
            $status = 'blocked';
        }

        return $this->item('feature_code', 'feature:' . $id, [
            'source_id' => 'feature:' . $id,
            'feature_id' => $id,
            'pattern' => $pattern,
            'enabled' => $enabled,
        ], $status, $issues);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $conditions
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function timeRoute(array $row, array $conditions): array
    {
        $id = trim((string) ($row['route_id'] ?? $row['id'] ?? ''));
        $group = trim((string) ($row['time_group_id'] ?? ''));
        // 0 / blank = the route has no time restriction.
        if ($id === '' || $group === '' || $group === '0') {
            return [];
        }
        $profile = '';
        foreach ($conditions as $condition) {
            $tg = trim((string) ($condition['time'] ?? $condition['timegroupid'] ?? $condition['time_group_id'] ?? ''));
            if ($tg === $group) {
                $profile = 'profile:' . $this->id($condition, 'timeconditions_id');
                break;
            }
        }
        $name = $this->named($row, 'name', 'Route ' . $id);
        $patterns = [];
        $raw = $row['patterns'] ?? [];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (is_array($raw)) {
            foreach ($raw as $pattern) {
                if (!is_array($pattern)) {
                    continue;
                }
                $prefix = trim((string) ($pattern['match_pattern_prefix'] ?? ''));
                $pass = trim((string) ($pattern['match_pattern_pass'] ?? ''));
                $match = $prefix . $pass;
                if ($match === '') {
                    continue;
                }
                $cid = ltrim(trim((string) ($pattern['match_cid'] ?? '')), '_');
                $patterns[] = ['match' => $match, 'match_cid' => preg_match('/^[0-9A-Z+*#!.XNZ\[\]-]+$/i', $cid) === 1 ? $cid : '', 'prepend' => trim((string) ($pattern['prepend_digits'] ?? '')), 'prefix_remove' => $prefix];
            }
        }
        $trunks = [];
        $rawTrunks = $row['trunks'] ?? [];
        if (is_array($rawTrunks)) {
            foreach ($rawTrunks as $trunk) {
                $tid = is_array($trunk) ? (string) ($trunk['trunk_id'] ?? '') : (string) $trunk;
                if ($tid !== '') {
                    $trunks[] = 'trunk:' . $tid;
                }
            }
        }

        return [
            $this->item('outbound_route', 'hours:route:' . $id, [
                'source_id' => 'hours:route:' . $id,
                'name' => $name,
                'patterns' => $patterns,
                'trunk_refs' => $trunks,
            ], 'new', []),
            $this->item('calling_policy', 'hours:policy:' . $id, [
                'source_id' => 'hours:policy:' . $id,
                'name' => $name . ' hours',
                'hours_only' => true,
                'route_ref' => 'hours:route:' . $id,
                'profile_ref' => $profile,
            ], 'new', []),
        ];
    }

    /** @return array{time_start: string, time_finish: string, weekday_start: string, weekday_finish: string, mday_start?: string, mday_finish?: string, month_start?: string, month_finish?: string}|null */
    private function interval(string $spec): ?array
    {
        $spec = trim($spec);
        if ($spec === '') {
            return null;
        }
        $parts = explode('|', $spec);
        $time = explode('-', $parts[0] ?? '*', 2);
        $dow = explode('-', $parts[1] ?? '*', 2);
        $mday = explode('-', $parts[2] ?? '*', 2);
        $month = explode('-', $parts[3] ?? '*', 2);
        $out = [
            'time_start' => $this->bound($time[0] ?? '*'),
            'time_finish' => $this->bound($time[1] ?? $time[0] ?? '*'),
            'weekday_start' => $this->weekday($this->bound($dow[0] ?? '*')),
            'weekday_finish' => $this->weekday($this->bound($dow[1] ?? $dow[0] ?? '*')),
        ];
        $ms = $this->bound($mday[0] ?? '*');
        $mf = $this->bound($mday[1] ?? $mday[0] ?? '*');
        if ($ms !== '' || $mf !== '') {
            $out['mday_start'] = $ms;
            $out['mday_finish'] = $mf !== '' ? $mf : $ms;
        }
        $mos = $this->month($this->bound($month[0] ?? '*'));
        $mof = $this->month($this->bound($month[1] ?? $month[0] ?? '*'));
        if ($mos !== '' || $mof !== '') {
            $out['month_start'] = $mos;
            $out['month_finish'] = $mof !== '' ? $mof : $mos;
        }
        if ($out['weekday_start'] !== '' && $out['weekday_finish'] === '') {
            $out['weekday_finish'] = $out['weekday_start'];
        }
        if ($out['weekday_finish'] !== '' && $out['weekday_start'] === '') {
            $out['weekday_start'] = $out['weekday_finish'];
        }

        return $out;
    }

    private function bound(string $value): string
    {
        $value = trim($value);

        return $value === '*' ? '' : $value;
    }

    private function weekday(string $value): string
    {
        $value = strtolower($value);
        $map = ['1' => 'mon', '2' => 'tue', '3' => 'wed', '4' => 'thu', '5' => 'fri', '6' => 'sat', '7' => 'sun'];
        if (isset($map[$value])) {
            return $map[$value];
        }
        $names = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

        return in_array($value, $names, true) ? $value : '';
    }

    private function month(string $value): string
    {
        $value = strtolower($value);
        $names = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

        return in_array($value, $names, true) ? $value : '';
    }

    private function featureId(string $module, string $name): ?string
    {
        $map = [
            'voicemail.check' => ['dialvoicemail'],
            'ext.cfa_set' => ['cfall', 'cf_toggle'],
            'ext.dnd_toggle' => ['dnd_toggle', 'dnd_on'],
            'call.directed_pickup' => ['pickupexten'],
            'call.group_pickup' => ['pickup'],
            'parking.default_lot' => ['parkedcall'],
            'paging.intercom' => ['intercom'],
            'queue.login' => ['que_toggle', 'que_login'],
            'queue.pause' => ['que_pause'],
            'businesshours.force_open' => ['daynight'],
        ];
        $best = null;
        $bestLen = 0;
        foreach ($map as $id => $needles) {
            foreach ($needles as $needle) {
                if (($name === $needle || str_contains($name, $needle) || ($module !== '' && str_contains($module . ':' . $name, $needle))) && strlen($needle) > $bestLen) {
                    $best = $id;
                    $bestLen = strlen($needle);
                }
            }
        }

        return $best;
    }

    /**
     * @param array<string, string> $taken
     * @return array<string, mixed>|null
     */
    private function conflict(string $number, array $taken, string $field): ?array
    {
        if (!isset($taken[$number])) {
            return null;
        }
        $suggest = $number;
        for ($i = 0; $i < 200; $i++) {
            $n = (int) $suggest + 1;
            if ($n < 10) {
                $n = 8000;
            }
            $suggest = (string) $n;
            if (!isset($taken[$suggest]) && preg_match('/^[0-9]{2,8}$/', $suggest) === 1) {
                break;
            }
        }

        return [
            'severity' => 'blocker',
            'code' => 'number_conflict',
            'field' => $field,
            'message_params' => ['number' => $number, 'owner' => $taken[$number]],
            'suggestion' => ['number' => $suggest, 'picker' => true],
        ];
    }

    /** @param array<string, list<string>> $kv */
    /** A queue value that may be on the queue row or in its key/value rows. */
    private function rowFirst(array $row, array $kv, string $key, string $default): string
    {
        $value = trim((string) ($row[$key] ?? ''));

        return $value !== '' ? $value : $this->first($kv, $key, $default);
    }

    /**
     * Music class name => item key. Streaming classes are not imported, so they are left out.
     *
     * @param list<array<string, mixed>> $music
     * @return array<string, string>
     */
    private function musicRefs(array $music): array
    {
        $out = [];
        foreach ($music as $row) {
            $name = strtolower(trim((string) ($row['category'] ?? $row['name'] ?? '')));
            $id = trim((string) ($row['id'] ?? ''));
            $type = strtolower(trim((string) ($row['type'] ?? 'files')));
            if ($name !== '' && $id !== '' && !in_array($type, ['application', 'custom'], true)) {
                $out[$name] = 'moh:' . $id;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $context */
    private function musicRef(string $name, array $context): ?string
    {
        $name = strtolower(trim($name));
        if ($name === '' || $name === 'ring' || $name === 'default' || $name === 'inherit' || $name === 'none') {
            return null;
        }

        return $context['music'][$name] ?? null;
    }

    private function first(array $kv, string $key, string $default): string
    {
        $value = $kv[$key][0] ?? $default;

        return trim($value);
    }

    /** @param array<string, mixed> $translated */
    private function deferred(array $translated): bool
    {
        return !empty($translated['deferred']);
    }

    private function recording(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, ['never', 'ondemand', 'always', 'force'], true) ? ($value === 'force' ? 'always' : $value) : 'never';
    }

    private function code(mixed $value): string
    {
        $code = ltrim(preg_replace('/\D/', '', (string) $value) ?? '', '0');
        if ($code === '' || strlen($code) > 4) {
            return '';
        }

        return $code;
    }

    /** @param array<string, mixed> $row */
    private function id(array $row, string $alt): string
    {
        $id = trim((string) ($row[$alt] ?? $row['id'] ?? ''));

        return $id;
    }

    /** @param array<string, mixed> $row */
    private function named(array $row, string $key, string $fallback): string
    {
        $name = trim((string) ($row[$key] ?? ''));

        return $name !== '' ? $name : $fallback;
    }

    /** @param array<string, mixed> $row */
    private function text(array $row, string ...$keys): string
    {
        foreach ($keys as $key) {
            $value = trim((string) ($row[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function set(mixed $value): bool
    {
        $value = trim((string) $value);

        return $value !== '' && $value !== '0';
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $edges
     * @param list<array<string, mixed>> $issues
     * @param array<string, mixed> $context
     */
    private function menuPort(array &$nodes, array &$edges, array &$issues, bool &$blocked, bool &$deferred, int &$y, string $match, string $dest, mixed $ret, array $context): void
    {
        if (trim($dest) === '') {
            return;
        }
        foreach ($edges as $edge) {
            if (($edge['match'] ?? '') === $match) {
                return;
            }
        }
        $translated = $this->destinations->translate($dest, $context);
        $issues = array_merge($issues, $translated['issues']);
        if (!empty($translated['blocked'])) {
            $blocked = true;
        }
        if (!empty($translated['deferred'])) {
            $deferred = true;
        }
        $config = [
            'destination_type' => !empty($translated['deferred']) ? 'hangup' : (string) $translated['type'],
            'destination_id' => '',
            'destination_arg' => (string) ($translated['arg'] ?? ''),
            'dest_ref' => !empty($translated['deferred']) ? (string) $translated['ref'] : '',
            'return_to_ivr' => $this->truthy($ret),
        ];
        if (!empty($translated['blocked'])) {
            $config['destination_type'] = '';
            $config['dest_blocked'] = true;
        }
        $nodes[] = ['id' => 'd-' . $match, 'kind' => 'destination', 'label' => $match, 'config' => $config, 'canvas_x' => 600, 'canvas_y' => $y];
        $edges[] = ['from' => 'menu', 'to' => 'd-' . $match, 'match' => $match];
        $y += 120;
    }

    private function truthy(mixed $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'on', 'true'], true);
    }

    private function falsey(mixed $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['0', 'no', 'off', 'false'], true);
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
