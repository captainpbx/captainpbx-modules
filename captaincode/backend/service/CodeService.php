<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

/**
 * Emergency codes: what is dialed, how the call asks for confirmation and location, who may call it,
 * who is alerted (overhead page groups; call-outs to ring groups, extensions and phone numbers) and
 * what is said. Targets are stored as references; their own settings stay in Paging / Ring groups.
 */
final class CodeService
{
    public const PRIORITIES = ['emergency', 'urgent', 'information'];
    public const ASK_LOCATION = ['off', 'optional', 'required'];
    public const DUPLICATE = ['new', 'join_rebroadcast', 'join_notify'];
    public const TARGET_KINDS = ['page', 'ringgroup', 'extension', 'phone'];
    public const PEOPLE_ROLES = ['caller', 'manager'];
    public const COLORS = ['blue', 'red', 'pink', 'amber', 'yellow', 'orange', 'green', 'purple', 'gray', 'black', 'white', 'brown', 'silver'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly DestinationRegistry $destinations,
        private readonly ExtensionLookup $extensions,
        private readonly PromptLookup $prompts,
        private readonly ApplyState $apply,
        private readonly CodeAudio $audio,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->codes($ctx)->filter([], 'dial_number') as $row) {
            $out[] = $this->present($ctx, $row);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        return $this->present($ctx, $this->row($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function row(TenantContext $ctx, string $id): array
    {
        $row = $this->codes($ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Emergency code not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(TenantContext $ctx, array $payload, string $who): array
    {
        [$fields, $targets, $callers] = $this->normalize($ctx, $payload, null);
        $id = $this->connection->transactional(function () use ($ctx, $fields, $targets, $callers, $who): string {
            $id = $this->codes($ctx)->insert($fields + ['live' => 0, 'created_by' => $who, 'updated_by' => $who]);
            $this->saveTargets($ctx, $id, $targets);
            $this->saveCallers($ctx, $id, $callers);

            return $id;
        });
        $this->audio->prepareCode($ctx, $this->row($ctx, $id));
        $this->apply->markPending();

        return $this->get($ctx, $id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(TenantContext $ctx, string $id, array $payload, string $who): array
    {
        $old = $this->row($ctx, $id);
        [$fields, $targets, $callers] = $this->normalize($ctx, $payload + $this->present($ctx, $old), $id);
        $this->connection->transactional(function () use ($ctx, $id, $fields, $targets, $callers, $who): void {
            $this->codes($ctx)->update($id, $fields + ['updated_by' => $who]);
            $this->saveTargets($ctx, $id, $targets);
            $this->saveCallers($ctx, $id, $callers);
        });
        $this->audio->prepareCode($ctx, $this->row($ctx, $id));
        $this->apply->markPending();

        return $this->get($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function setEnabled(TenantContext $ctx, string $id, bool $enabled, string $who): array
    {
        $this->row($ctx, $id);
        $this->codes($ctx)->update($id, ['enabled' => $enabled ? 1 : 0, 'updated_by' => $who]);
        $this->apply->markPending();

        return $this->get($ctx, $id);
    }

    /** Testing → live needs every readiness check that blocks to pass. */
    public function setLive(TenantContext $ctx, string $id, bool $live, string $who): array
    {
        $row = $this->row($ctx, $id);
        if ($live) {
            $ready = $this->readiness($ctx, $row);
            if (!$ready['ready']) {
                throw new ValidationException(['live' => ['Fix the items marked on the checklist before going live.']]);
            }
        }
        $this->codes($ctx)->update($id, ['live' => $live ? 1 : 0, 'updated_by' => $who]);
        $this->apply->markPending();

        return $this->get($ctx, $id);
    }

    /** Soft delete: incidents keep their snapshot, the number is freed. */
    public function delete(TenantContext $ctx, string $id, string $who): void
    {
        $this->row($ctx, $id);
        $this->codes($ctx)->update($id, ['updated_by' => $who, 'enabled' => 0]);
        $this->codes($ctx)->delete($id);
        $this->apply->markPending();
    }

    /** Who uses this number among Captain Code's codes (for the shared number check). */
    public function ownerOf(TenantContext $ctx, string $number, ?string $except = null): ?string
    {
        foreach ($this->codes($ctx)->where(['dial_number' => $number]) as $row) {
            if ((string) $row['id'] !== (string) $except) {
                return 'emergency code ' . (string) $row['name'];
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function targets(TenantContext $ctx, string $codeId): array
    {
        return $this->factory->tenant('captaincode_code_targets', $ctx)->filter([['code_id', '=', $codeId]], 'sort');
    }

    /** People allowed to call the code (when the code limits callers). */
    public function callers(TenantContext $ctx, string $codeId): array
    {
        return $this->people($ctx, $codeId, 'caller');
    }

    /**
     * People on a code by role: caller, notify (portal alert only) or manager.
     *
     * @return list<array<string, mixed>>
     */
    public function people(TenantContext $ctx, string $codeId, ?string $role = null): array
    {
        $where = ['code_id' => $codeId];
        if ($role !== null) {
            $where['role'] = $role;
        }

        return $this->factory->tenant('captaincode_code_people', $ctx)->where($where);
    }

    /**
     * Name and dial details of a target, or null when the page group / ring group / extension is gone
     * or turned off.
     *
     * @param array<string, mixed> $t
     * @return array{name: string, number: string, context: string}|null
     */
    public function resolveTarget(TenantContext $ctx, array $t): ?array
    {
        $kind = (string) $t['kind'];
        if ($kind === 'phone') {
            $num = (string) ($t['phone_number'] ?? '');

            return $num === '' ? null : ['name' => (string) ($t['label'] ?: $num), 'number' => $num, 'context' => 'outbound'];
        }
        $type = $kind === 'page' ? 'page' : ($kind === 'ringgroup' ? 'ringgroup' : 'extension');
        $ref = new DestinationRef($type, (string) $t['target_id']);
        if (!$this->destinations->exists($ctx, $ref)) {
            return null;
        }
        try {
            $lines = $this->destinations->compile($ctx, $ref);
        } catch (\Throwable) {
            return null;
        }
        if (preg_match('/^Goto\(([A-Za-z0-9_-]+),([0-9]+),1\)$/', (string) ($lines[0] ?? ''), $m) !== 1) {
            return null;
        }

        return ['name' => $this->destinations->labelFor($ctx, $ref), 'number' => $m[2], 'context' => $m[1]];
    }

    /**
     * Checklist shown before a code goes live. "block" items must pass; "warn" items are advice.
     *
     * @param array<string, mixed> $row
     * @return array{ready: bool, checks: list<array{key: string, ok: bool, level: string, detail: string}>}
     */
    public function readiness(TenantContext $ctx, array $row): array
    {
        $checks = [];
        $add = static function (string $key, bool $ok, string $level, string $detail) use (&$checks): void {
            $checks[] = ['key' => $key, 'ok' => $ok, 'level' => $level, 'detail' => $detail];
        };
        $owner = $this->numberOwnerOutside($ctx, (string) $row['dial_number']);
        $add('number', $owner === null, 'block', $owner === null ? (string) $row['dial_number'] : 'Also used by ' . $owner);

        $targets = $this->targets($ctx, (string) $row['id']);
        $missing = [];
        $pages = 0;
        $skipBusy = [];
        $voicemail = [];
        foreach ($targets as $t) {
            $r = $this->resolveTarget($ctx, $t);
            if ($r === null) {
                $missing[] = (string) ($t['label'] ?: $t['kind']);
                continue;
            }
            if ($t['kind'] === 'page') {
                ++$pages;
                $pg = $this->factory->tenant('page_groups', $ctx)->find((string) $t['target_id']);
                if ($pg !== null && (string) ($pg['busy_mode'] ?? 'skip') === 'skip') {
                    $skipBusy[] = (string) $pg['name'];
                }
            }
            if ($t['kind'] === 'ringgroup') {
                $rg = $this->factory->tenant('ringgroups', $ctx)->find((string) $t['target_id']);
                if (is_array($rg) && str_contains((string) ($rg['destination_type'] ?? ''), 'voicemail')) {
                    $voicemail[] = (string) $rg['name'];
                }
            }
        }
        $add('targets', $targets !== [] && $missing === [], 'block', $targets === [] ? 'Nobody is alerted yet' : ($missing === [] ? count($targets) . ' alerted' : 'Missing or turned off: ' . implode(', ', $missing)));
        $needsAudio = in_array((string) $row['priority'], ['emergency', 'urgent'], true);
        $audioOk = $this->audio->messageReady($ctx, $row);
        $add('audio', $audioOk, $needsAudio ? 'block' : 'warn', $audioOk ? 'Ready' : 'The announcement has no audio yet (add a recording, or text with Captain AI working)');
        if ($needsAudio && $pages > 0) {
            $add('busy_phones', $skipBusy === [], 'warn', $skipBusy === [] ? 'Page groups page everyone' : 'Phones on a call will not hear: ' . implode(', ', $skipBusy) . '. Set these page groups to page everyone.');
        }
        if ($voicemail !== []) {
            $add('voicemail', false, 'warn', 'If nobody answers, these ring groups go to voicemail and may record the announcement: ' . implode(', ', $voicemail));
        }
        $ready = true;
        foreach ($checks as $c) {
            if ($c['level'] === 'block' && !$c['ok']) {
                $ready = false;
            }
        }

        return ['ready' => $ready, 'checks' => $checks];
    }

    /** @return array<string, mixed> */
    private function present(TenantContext $ctx, array $row): array
    {
        $targets = [];
        foreach ($this->targets($ctx, (string) $row['id']) as $t) {
            $r = $this->resolveTarget($ctx, $t);
            $targets[] = [
                'kind' => (string) $t['kind'],
                'target_id' => $t['target_id'] !== null ? (string) $t['target_id'] : null,
                'phone_number' => (string) ($t['phone_number'] ?? ''),
                'label' => (string) ($t['label'] ?? ''),
                'name' => $r['name'] ?? '',
                'missing' => $r === null,
                'ring_time' => (int) $t['ring_time'],
                'retries' => (int) $t['retries'],
                'retry_gap' => (int) $t['retry_gap'],
            ];
        }
        $people = [];
        $callers = [];
        foreach ($this->people($ctx, (string) $row['id']) as $c) {
            $people[] = ['role' => (string) $c['role'], 'kind' => (string) $c['kind'], 'ref_id' => (string) $c['ref_id']];
            if ((string) $c['role'] === 'caller') {
                $callers[] = ['kind' => (string) $c['kind'], 'ref_id' => (string) $c['ref_id']];
            }
        }

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'short_name' => (string) $row['short_name'],
            'description' => (string) ($row['description'] ?? ''),
            'category' => (string) ($row['category'] ?? ''),
            'color' => (string) $row['color'],
            'priority' => (string) $row['priority'],
            'dial_number' => (string) $row['dial_number'],
            'ask_location' => (string) $row['ask_location'],
            'location_attempts' => (int) $row['location_attempts'],
            'ask_confirm' => (bool) $row['ask_confirm'],
            'confirm_key' => (string) $row['confirm_key'],
            'cancel_key' => (string) $row['cancel_key'],
            'allow_mode' => (string) $row['allow_mode'],
            'callers' => $callers,
            'people' => $people,
            'duplicate_policy' => (string) $row['duplicate_policy'],
            'message_text' => (string) ($row['message_text'] ?? ''),
            'message_prompt_id' => $row['message_prompt_id'] !== null ? (string) $row['message_prompt_id'] : null,
            'voice' => (string) ($row['voice'] ?? ''),
            'repeat_count' => (int) $row['repeat_count'],
            'repeat_interval' => (int) $row['repeat_interval'],
            'tone' => (bool) $row['tone'],
            'allclear_enabled' => (bool) $row['allclear_enabled'],
            'allclear_text' => (string) ($row['allclear_text'] ?? ''),
            'allclear_prompt_id' => $row['allclear_prompt_id'] !== null ? (string) $row['allclear_prompt_id'] : null,
            'enabled' => (bool) $row['enabled'],
            'live' => (bool) $row['live'],
            'targets' => $targets,
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'updated_by' => (string) ($row['updated_by'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<array<string, string>>}
     */
    private function normalize(TenantContext $ctx, array $p, ?string $id): array
    {
        $errors = [];
        $str = static fn (string $k, int $max): string => mb_substr(trim((string) ($p[$k] ?? '')), 0, $max);
        $name = $str('name', 128);
        if ($name === '') {
            $errors['name'][] = 'Enter a name, for example "Code Blue".';
        }
        $short = $str('short_name', 32);
        if ($short === '') {
            $short = mb_substr($name, 0, 32);
        }
        $number = $str('dial_number', 16);
        if (preg_match('/^[0-9]{2,8}$/', $number) !== 1) {
            $errors['dial_number'][] = 'Use 2 to 8 digits, for example 5555.';
        } else {
            $owner = $this->ownerOf($ctx, $number, $id) ?? $this->numberOwnerOutside($ctx, $number);
            if ($owner !== null) {
                $errors['dial_number'][] = 'Already used by ' . $owner . '.';
            }
        }
        $priority = (string) ($p['priority'] ?? 'emergency');
        if (!in_array($priority, self::PRIORITIES, true)) {
            $errors['priority'][] = 'Choose Emergency, Urgent or Information.';
        }
        $color = (string) ($p['color'] ?? 'red');
        if (!in_array($color, self::COLORS, true)) {
            $color = 'red';
        }
        $askLocation = (string) ($p['ask_location'] ?? 'off');
        if (!in_array($askLocation, self::ASK_LOCATION, true)) {
            $errors['ask_location'][] = 'Choose Off, Optional or Required.';
        }
        $attempts = (int) ($p['location_attempts'] ?? 2);
        if ($attempts < 1 || $attempts > 3) {
            $errors['location_attempts'][] = 'Allow 1 to 3 tries.';
        }
        $askConfirm = filter_var($p['ask_confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $confirmKey = (string) ($p['confirm_key'] ?? '1');
        $cancelKey = (string) ($p['cancel_key'] ?? '*');
        if (preg_match('/^[0-9*#]$/', $confirmKey) !== 1) {
            $errors['confirm_key'][] = 'Use one key: 0-9, * or #.';
        }
        if (preg_match('/^[0-9*#]$/', $cancelKey) !== 1 || $cancelKey === $confirmKey) {
            $errors['cancel_key'][] = 'Use one key different from the confirm key.';
        }
        $allowMode = (string) ($p['allow_mode'] ?? 'all');
        if (!in_array($allowMode, ['all', 'list'], true)) {
            $errors['allow_mode'][] = 'Choose All phones or Only listed.';
        }
        // People: "people" with roles; older clients send only "callers".
        $rawPeople = is_array($p['people'] ?? null) ? $p['people'] : array_map(
            static fn (array $c): array => $c + ['role' => 'caller'],
            array_values(array_filter(is_array($p['callers'] ?? null) ? $p['callers'] : [], 'is_array')),
        );
        $callers = [];
        $seen = [];
        foreach ($rawPeople as $c) {
            if (!is_array($c)) {
                continue;
            }
            $role = (string) ($c['role'] ?? '');
            $kind = (string) ($c['kind'] ?? '');
            $ref = (string) ($c['ref_id'] ?? '');
            if (!in_array($role, self::PEOPLE_ROLES, true) || !in_array($kind, ['extension', 'team'], true) || $ref === '' || isset($seen[$role . $kind . $ref])) {
                continue;
            }
            if ($kind === 'extension' && $this->extensionNumber($ctx, $ref) === null) {
                $errors['people'][] = 'One of the listed phones no longer exists.';
                continue;
            }
            $seen[$role . $kind . $ref] = true;
            $callers[] = ['role' => $role, 'kind' => $kind, 'ref_id' => $ref];
        }
        if ($allowMode === 'list' && array_filter($callers, static fn (array $c): bool => $c['role'] === 'caller') === []) {
            $errors['people'][] = 'List at least one phone or team that may call this code.';
        }
        $duplicate = (string) ($p['duplicate_policy'] ?? 'new');
        if (!in_array($duplicate, self::DUPLICATE, true)) {
            $errors['duplicate_policy'][] = 'Choose what happens when the code is already active.';
        }
        $message = $str('message_text', 700);
        $messagePrompt = $this->promptId($ctx, $p['message_prompt_id'] ?? null, 'message_prompt_id', $errors);
        if ($message === '' && $messagePrompt === null) {
            $errors['message_text'][] = 'Add the announcement: text for Captain AI, or a recording.';
        }
        $repeat = (int) ($p['repeat_count'] ?? 3);
        if ($repeat < 1 || $repeat > 10) {
            $errors['repeat_count'][] = 'Repeat 1 to 10 times.';
        }
        $interval = (int) ($p['repeat_interval'] ?? 5);
        if ($interval < 0 || $interval > 120) {
            $errors['repeat_interval'][] = 'Wait 0 to 120 seconds between repeats.';
        }
        $allclearText = $str('allclear_text', 400);
        $allclearPrompt = $this->promptId($ctx, $p['allclear_prompt_id'] ?? null, 'allclear_prompt_id', $errors);

        $targets = [];
        $sort = 0;
        foreach (is_array($p['targets'] ?? null) ? $p['targets'] : [] as $t) {
            $kind = (string) ($t['kind'] ?? '');
            if (!in_array($kind, self::TARGET_KINDS, true)) {
                continue;
            }
            $ring = max(10, min(120, (int) ($t['ring_time'] ?? 30)));
            $retries = max(0, min(3, (int) ($t['retries'] ?? 1)));
            $gap = max(5, min(300, (int) ($t['retry_gap'] ?? 30)));
            if ($kind === 'phone') {
                $num = preg_replace('/[^0-9+]/', '', (string) ($t['phone_number'] ?? '')) ?? '';
                if (preg_match('/^\+?[0-9]{3,20}$/', $num) !== 1) {
                    $errors['targets'][] = 'Phone numbers need 3 to 20 digits.';
                    continue;
                }
                $targets[] = ['kind' => 'phone', 'target_id' => null, 'phone_number' => $num, 'label' => mb_substr(trim((string) ($t['label'] ?? '')), 0, 128), 'ring_time' => $ring, 'retries' => $retries, 'retry_gap' => $gap, 'sort' => $sort++];
                continue;
            }
            $tid = (string) ($t['target_id'] ?? '');
            $resolved = $tid !== '' ? $this->resolveTarget($ctx, ['kind' => $kind, 'target_id' => $tid, 'phone_number' => null, 'label' => null]) : null;
            if ($resolved === null) {
                $errors['targets'][] = 'A selected ' . ($kind === 'page' ? 'page group' : ($kind === 'ringgroup' ? 'ring group' : 'extension')) . ' does not exist or is turned off.';
                continue;
            }
            $targets[] = ['kind' => $kind, 'target_id' => $tid, 'phone_number' => null, 'label' => $resolved['name'], 'ring_time' => $ring, 'retries' => $retries, 'retry_gap' => $gap, 'sort' => $sort++];
        }
        if ($targets === []) {
            $errors['targets'][] = 'Choose at least one page group, ring group, extension or phone number to alert.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [[
            'name' => $name,
            'short_name' => $short,
            'description' => $str('description', 2000),
            'category' => $str('category', 64),
            'color' => $color,
            'priority' => $priority,
            'dial_number' => $number,
            'ask_location' => $askLocation,
            'location_attempts' => $attempts,
            'ask_confirm' => $askConfirm ? 1 : 0,
            'confirm_key' => $confirmKey,
            'cancel_key' => $cancelKey,
            'allow_mode' => $allowMode,
            'duplicate_policy' => $duplicate,
            'message_text' => $message,
            'message_prompt_id' => $messagePrompt,
            'voice' => $str('voice', 64),
            'repeat_count' => $repeat,
            'repeat_interval' => $interval,
            'tone' => filter_var($p['tone'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'allclear_enabled' => filter_var($p['allclear_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'allclear_text' => $allclearText,
            'allclear_prompt_id' => $allclearPrompt,
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ], $targets, $callers];
    }

    /** @param array<string, list<string>> $errors */
    private function promptId(TenantContext $ctx, mixed $raw, string $field, array &$errors): ?string
    {
        $id = trim((string) ($raw ?? ''));
        if ($id === '') {
            return null;
        }
        if (!$this->prompts->exists($ctx, $id)) {
            $errors[$field][] = 'That recording is no longer in Sounds → Prompts.';

            return null;
        }

        return $id;
    }

    /** Number used by an extension, page group, ring group, conference, parking lot or queue. */
    public function numberOwnerOutside(TenantContext $ctx, string $number): ?string
    {
        if ($this->extensions->idByNumber((string) $ctx->tenantId(), $number) !== null) {
            return 'extension ' . $number;
        }
        $checks = [
            ['page_groups', 'extension', 'page group'],
            ['ringgroups', 'extension', 'ring group'],
            ['conference_rooms', 'number', 'conference room'],
            ['parking_lots', 'lot_extension', 'parking lot'],
            ['queues', 'number', 'queue'],
        ];
        foreach ($checks as [$table, $column, $label]) {
            try {
                foreach ($this->factory->tenant($table, $ctx)->where([$column => $number]) as $row) {
                    return $label . ' ' . (string) ($row['name'] ?? $number);
                }
            } catch (\Throwable) {
                // Module not installed: nothing can clash with it.
            }
        }

        return null;
    }

    private function extensionNumber(TenantContext $ctx, string $extensionId): ?string
    {
        foreach ($this->extensions->compileHints() as $h) {
            if ((string) $h['tenant_id'] === (string) $ctx->tenantId() && (string) $h['id'] === $extensionId) {
                return (string) $h['number'];
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $targets */
    private function saveTargets(TenantContext $ctx, string $codeId, array $targets): void
    {
        $rows = $this->factory->tenant('captaincode_code_targets', $ctx);
        foreach ($rows->where(['code_id' => $codeId]) as $old) {
            $rows->forceDelete((string) $old['id']);
        }
        foreach ($targets as $t) {
            $rows->insert($t + ['code_id' => $codeId]);
        }
    }

    /** @param list<array<string, string>> $callers people with role, kind and ref_id */
    private function saveCallers(TenantContext $ctx, string $codeId, array $callers): void
    {
        $rows = $this->factory->tenant('captaincode_code_people', $ctx);
        foreach ($rows->where(['code_id' => $codeId]) as $old) {
            $rows->forceDelete((string) $old['id']);
        }
        foreach ($callers as $c) {
            $rows->insert($c + ['code_id' => $codeId]);
        }
    }

    private function codes(TenantContext $ctx): \CaptainPbx\CaptainCore\Database\Repository\Records
    {
        return $this->factory->tenant('captaincode_codes', $ctx, true);
    }
}
