<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachEngine;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachRefused;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachSpeech;

final class TypeService
{
    private const TABLE = 'captainremind_types';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TemplateCatalog $templates,
        private readonly TypeNormalizer $normalizer,
        private readonly CaptainRemindSettingsService $settings,
        private readonly ScriptBuilder $scripts,
        private readonly OutreachDispatcher $dispatcher,
        private readonly OutreachSpeech $speech,
        private readonly TouchPlanner $planner,
        private readonly ApplyState $apply,
        private readonly Connection $connection,
        private readonly PromptLookup $prompts,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx): array
    {
        $out = [];
        $usage = $this->usage($ctx);
        foreach ($this->factory->tenant(self::TABLE, $ctx)->filter([], 'name', 'ASC') as $row) {
            $public = $this->publicRow($row);
            $public['usage'] = $usage[(string) $row['id']] ?? ['total' => 0, 'upcoming' => 0];
            $out[] = $public;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        $row = $this->factory->tenant(self::TABLE, $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Reminder type not found');
        }

        return $this->publicRow($row);
    }

    /**
     * A template merged with the wizard's answers. Anything not sent keeps the template value.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(TenantContext $ctx, array $payload): array
    {
        $base = [];
        $templateKey = (string) ($payload['template_key'] ?? '');
        if ($templateKey !== '') {
            $template = $this->templates->find($templateKey);
            if ($template === null) {
                throw new ValidationException(['template_key' => ['unknown']]);
            }
            $base = $template;
            $base['template_key'] = $templateKey;
            unset($base['key'], $base['description']);
        }
        $merged = array_replace($base, $payload);
        if (($merged['name'] ?? '') === '' && isset($base['name'])) {
            $merged['name'] = $base['name'];
        }
        $merged['name'] = $this->uniqueName($ctx, (string) ($merged['name'] ?? ''));
        // New types start in testing: reminders can be added but nobody is called until it goes live.
        $merged['paused'] = array_key_exists('paused', $payload) ? !empty($payload['paused']) : true;
        $fields = $this->normalizer->normalize($merged);
        $id = $this->factory->tenant(self::TABLE, $ctx)->insert($fields);
        $this->markApplyIfTransfers($fields);

        return $this->get($ctx, $id);
    }

    /** @param array<string, mixed> $payload */
    public function update(TenantContext $ctx, string $id, array $payload): array
    {
        $current = $this->get($ctx, $id);
        $merged = array_replace($current, $payload);
        if (isset($payload['rules']) && is_array($payload['rules'])) {
            $merged['rules'] = array_replace($current['rules'], $payload['rules']);
        }
        if (isset($payload['script']) && is_array($payload['script'])) {
            $merged['script'] = array_replace($current['script'], $payload['script']);
        }
        if (strcasecmp((string) $merged['name'], (string) $current['name']) !== 0) {
            foreach ($this->factory->tenant(self::TABLE, $ctx)->where(['name' => (string) $merged['name']]) as $other) {
                if ((string) $other['id'] !== $id) {
                    throw new ValidationException(['name' => ['taken']]);
                }
            }
        }
        $fields = $this->normalizer->normalize($merged);
        $this->factory->tenant(self::TABLE, $ctx)->update($id, $fields);
        $this->markApplyIfTransfers($fields, $current);
        $this->planner->replanType($ctx, $id);

        return $this->get($ctx, $id);
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        $this->get($ctx, $id);
        $inUse = $this->factory->tenant('captainremind_reminders', $ctx)->count([['type_id', '=', $id]]);
        if ($inUse > 0) {
            throw new ConflictException('This type still has reminders. Delete or move them first, or pause the type instead.');
        }
        $this->factory->tenant(self::TABLE, $ctx)->forceDelete($id);
        $this->apply->markPending();
    }

    /**
     * Renders every sentence of a type with sample data so the admin can listen before saving.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function preview(TenantContext $ctx, array $draft): array
    {
        $type = $this->draftType($draft);
        $settings = $this->settings->get($ctx);
        $values = $this->scripts->sampleValues($type, $settings, (string) $settings['timezone']);
        $texts = $this->scripts->texts($type, $values);
        $voice = $this->scripts->voiceFor($type, $settings);
        $available = $this->speech->available($ctx);
        $script = $type['script'];
        $order = [['main', $script['message_prompt_id'] ?? null, $texts['main']]];
        if (!empty($script['message_prompt_id']) && !empty($script['say_due_after'])) {
            $order[] = ['due', null, ''];
        }
        if (empty($script['message_prompt_id'])) {
            $order[] = ['menu', null, $texts['menu']];
        }
        foreach ($type['keys'] as $k) {
            if (($k['action'] ?? '') !== 'repeat') {
                $order[] = ['reply_' . $k['key'], $k['reply_prompt_id'] ?? null, $texts['replies'][(string) $k['key']] ?? ''];
            }
        }
        $clips = [];
        foreach ($order as [$part, $promptId, $text]) {
            if ($part === 'due') {
                $clips[] = ['part' => 'due', 'kind' => 'system', 'text' => trim(($values['due_date'] ?? '') . ' ' . ($values['due_time'] ?? '')), 'url' => null];
                continue;
            }
            if ($promptId !== null && $promptId !== '') {
                $clips[] = ['part' => $part, 'kind' => 'recording', 'text' => '', 'url' => '/api/v1/prompts/' . $promptId . '/stream'];
                continue;
            }
            if (trim($text) === '') {
                continue;
            }
            $path = $available ? $this->speech->render($ctx, $text, $voice) : null;
            $hash = $this->speech->hashFor(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), $voice);
            $clips[] = ['part' => $part, 'kind' => 'voice', 'text' => $text, 'url' => $path !== null ? '/api/v1/captainremind/speech/' . $hash : null];
        }

        return ['voice_available' => $available, 'voice' => $voice, 'values' => $values, 'clips' => $clips];
    }

    /**
     * Speaks one piece of text with example details, for the audio dialog's preview button.
     *
     * @return array{text: string, url: string|null, voice_available: bool}
     */
    public function speakSample(TenantContext $ctx, string $text, string $voice, string $language): array
    {
        $settings = $this->settings->get($ctx);
        $type = ['variables' => [], 'language' => $language, 'voice' => $voice];
        $values = $this->scripts->sampleValues($type, $settings, (string) $settings['timezone']);
        $filled = $this->scripts->fill(mb_substr($text, 0, 700), $values);
        $voiceId = $this->scripts->voiceFor($type, $settings);
        $available = $this->speech->available($ctx);
        $path = $available && $filled !== '' ? $this->speech->render($ctx, $filled, $voiceId) : null;

        return [
            'text' => $filled,
            'url' => $path !== null ? '/api/v1/captainremind/speech/' . $this->speech->hashFor(trim(preg_replace('/\s+/u', ' ', $filled) ?? ''), $voiceId) : null,
            'voice_available' => $available,
        ];
    }

    /**
     * Places a real call with sample data, to the admin's own phone or extension.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function testCall(TenantContext $ctx, array $draft, string $number, string $dialKind): array
    {
        $type = $this->draftType($draft);
        $settings = $this->settings->get($ctx);
        $dialKind = $dialKind === 'extension' ? 'extension' : 'pstn';
        $values = $this->scripts->sampleValues($type, $settings, (string) $settings['timezone']);
        try {
            $request = $this->scripts->request($ctx, $type, $settings, $values, 'remind-test:' . ($type['id'] ?? 'draft'), $number, $dialKind, (string) $settings['timezone'], true);
            $attemptId = $this->dispatcher->submit($request);
        } catch (VoiceNotReady) {
            throw new ValidationException(['voice' => ['not_ready']]);
        } catch (OutreachRefused $e) {
            throw new ValidationException(['number' => [$e->reason]]);
        }
        $started = $this->dispatcher instanceof OutreachEngine && $this->dispatcher->dialNow($ctx, $attemptId);

        return ['attempt_id' => $attemptId, 'started' => $started];
    }

    /**
     * Everything to check before a type goes live. Each check says what is wrong and how to fix it.
     *
     * @return array{ready: bool, live: bool, checks: list<array{key: string, status: string, detail: string}>, last_test: array<string, mixed>|null}
     */
    public function readiness(TenantContext $ctx, string $id): array
    {
        $type = $this->get($ctx, $id);
        $settings = $this->settings->get($ctx);
        $tid = $ctx->tenantId();
        $checks = [];
        $add = static function (string $key, string $status, string $detail = '') use (&$checks): void {
            $checks[] = ['key' => $key, 'status' => $status, 'detail' => $detail];
        };

        [$missing, $silent] = $this->audioGaps($ctx, $type);
        $add('audio', $missing !== [] ? 'error' : ($silent !== [] ? 'warning' : 'ok'), implode(', ', $missing !== [] ? $missing : $silent));
        $routes = (int) ($this->connection->selectOne(
            'SELECT COUNT(*) AS c FROM outbound_routes WHERE tenant_id = ? AND enabled = 1',
            [$tid],
        )['c'] ?? 0);
        $add('outbound_route', $routes > 0 ? 'ok' : 'error', (string) $routes);
        $callerId = (string) ($type['caller_id'] ?: $settings['caller_id']);
        $add('caller_id', $callerId !== '' ? 'ok' : 'warning', $callerId);
        $add('business_name', trim((string) $settings['business_name']) !== '' ? 'ok' : 'warning', (string) $settings['business_name']);
        $days = array_intersect($type['rules']['window_days'] ?? [], $settings['window_days']);
        $add('calling_hours', $days !== [] ? 'ok' : 'error', $type['rules']['window_start'] . '-' . $type['rules']['window_end']);
        $missing = [];
        foreach ($type['keys'] as $k) {
            if (($k['action'] ?? '') === 'transfer' && empty($k['dest'])) {
                $missing[] = (string) $k['key'];
            }
        }
        $add('transfers', $missing === [] ? 'ok' : 'warning', implode(', ', $missing));
        $add('apply', $this->apply->pending() ? 'warning' : 'ok');

        $last = $this->connection->selectOne(
            "SELECT id, state, result, keys_pressed, answered_at, amd, linkedid, started_at, number FROM outreach_attempts"
            . " WHERE tenant_id = ? AND request_tag = ? ORDER BY created_at DESC LIMIT 1",
            [$tid, 'remind-test:' . $id],
        );
        $passed = $last !== null && (string) $last['state'] === 'done' && (string) ($last['answered_at'] ?? '') !== ''
            && (string) ($last['keys_pressed'] ?? '') !== '';
        $add('test_call', $passed ? 'ok' : 'warning', $last !== null ? (string) ($last['result'] ?? '') : '');

        $ready = !in_array('error', array_column($checks, 'status'), true);

        return [
            'ready' => $ready,
            'live' => !$type['paused'],
            'checks' => $checks,
            'last_test' => $last === null ? null : [
                'id' => (string) $last['id'],
                'number' => (string) $last['number'],
                'result' => (string) ($last['result'] ?? ''),
                'keys' => (string) ($last['keys_pressed'] ?? ''),
                'answered' => (string) ($last['answered_at'] ?? '') !== '',
                'at' => ReminderService::iso((string) ($last['started_at'] ?? '')),
            ],
        ];
    }

    /**
     * Parts that cannot be played: a missing recording, or text while Captain AI is not available.
     * Returns [required parts that block calls, optional parts that would be silent].
     *
     * @param array<string, mixed> $type
     * @return array{0: list<string>, 1: list<string>}
     */
    public function audioGaps(TenantContext $ctx, array $type): array
    {
        $voice = $this->speech->available($ctx);
        $script = $type['script'];
        $playable = function (?string $promptId, string $text) use ($ctx, $voice): bool {
            if ($promptId !== null && $promptId !== '') {
                return $this->prompts->playbackPath($ctx, $promptId) !== null;
            }

            return trim($text) !== '' && $voice;
        };
        $missing = [];
        $silent = [];
        if (!$playable($script['message_prompt_id'] ?? null, (string) ($script['message'] ?? ''))) {
            $missing[] = 'message';
        }
        if (($script['identity']['mode'] ?? 'none') !== 'none' && !$playable($script['identity']['prompt_id'] ?? null, (string) ($script['identity']['prompt'] ?? ''))) {
            $missing[] = 'identity question';
        }
        foreach ($type['keys'] as $k) {
            if (($k['action'] ?? '') === 'repeat') {
                continue;
            }
            if (!empty($k['confirm_twice']) && !$playable($k['confirm_prompt_id'] ?? null, (string) ($k['confirm_prompt'] ?? '') ?: 'x')) {
                $missing[] = 'second press for key ' . $k['key'];
            }
            if (!$playable($k['reply_prompt_id'] ?? null, (string) ($k['reply'] ?? ''))) {
                $silent[] = 'reply after key ' . $k['key'];
            }
        }

        return [$missing, $silent];
    }


    /**
     * Step-by-step progress of a test call for the test panel.
     *
     * @return array<string, mixed>
     */
    public function testStatus(TenantContext $ctx, string $attemptId): array
    {
        $a = $this->dispatcher->attempt($ctx, $attemptId);
        if ($a === null) {
            throw new NotFoundException('Call not found');
        }
        $linkedid = (string) ($a['linkedid'] ?? '');
        $cdr = null;
        if ($linkedid !== '') {
            $cdr = $this->connection->selectOne(
                'SELECT source, destination, direction, disposition, billsec, end_at, recording_relative FROM cdr_records'
                . ' WHERE tenant_id = ? AND linkedid = ? LIMIT 1',
                [$ctx->tenantId(), $linkedid],
            );
        }

        return [
            'state' => (string) $a['state'],
            'result' => (string) ($a['result'] ?? ''),
            'keys' => (string) ($a['keys_pressed'] ?? ''),
            'answered' => (string) ($a['answered_at'] ?? '') !== '',
            'amd' => (string) ($a['amd'] ?? ''),
            'dial_status' => (string) ($a['dial_status'] ?? ''),
            'seconds' => (int) ($a['seconds'] ?? 0),
            'linkedid' => $linkedid,
            'cdr' => $cdr === null ? null : [
                'source' => (string) $cdr['source'],
                'destination' => (string) $cdr['destination'],
                'direction' => (string) $cdr['direction'],
                'disposition' => (string) $cdr['disposition'],
                'billsec' => (int) $cdr['billsec'],
                'closed' => (string) ($cdr['end_at'] ?? '') !== '',
                'recorded' => (string) ($cdr['recording_relative'] ?? '') !== '',
            ],
        ];
    }

    /** Turn a tested type on (or off again) for real reminders. */
    public function setLive(TenantContext $ctx, string $id, bool $live): array
    {
        $this->get($ctx, $id);
        $this->factory->tenant(self::TABLE, $ctx)->update($id, ['paused' => $live ? 0 : 1]);
        $this->planner->replanType($ctx, $id);

        return $this->get($ctx, $id);
    }

    /**
     * A draft from the editor (unsaved), or a saved type when only its id is sent.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function draftType(array $draft): array
    {
        if (($draft['template_key'] ?? '') !== '' && !isset($draft['script'])) {
            $template = $this->templates->find((string) $draft['template_key']);
            if ($template !== null) {
                $draft = array_replace($template, $draft);
            }
        }
        if (($draft['name'] ?? '') === '') {
            $draft['name'] = 'Preview';
        }
        $fields = $this->normalizer->normalize($draft);
        $fields['id'] = (string) ($draft['id'] ?? 'draft');

        return $this->publicRow($fields);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function publicRow(array $row): array
    {
        $json = static function (mixed $v, mixed $fallback): mixed {
            if (is_array($v)) {
                return $v;
            }
            $d = json_decode((string) $v, true);

            return is_array($d) ? $d : $fallback;
        };

        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'template_key' => (string) ($row['template_key'] ?? ''),
            'industry' => (string) ($row['industry'] ?? ''),
            'category' => (string) ($row['category'] ?? 'service'),
            'color' => (string) ($row['color'] ?? ''),
            'language' => (string) ($row['language'] ?? 'en'),
            'voice' => (string) ($row['voice'] ?? ''),
            'caller_id' => (string) ($row['caller_id'] ?? ''),
            'variables' => $json($row['variables'] ?? null, []),
            'script' => $json($row['script'] ?? null, []),
            'keys' => $json($row['keys_map'] ?? null, []),
            'outcomes' => $json($row['outcomes'] ?? null, []),
            'schedule' => $json($row['schedule'] ?? null, []),
            'rules' => $json($row['rules'] ?? null, []),
            'paused' => !empty($row['paused']),
        ];
    }

    /** @return array<string, array{total: int, upcoming: int}> */
    private function usage(TenantContext $ctx): array
    {
        $out = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach ($this->factory->tenant('captainremind_reminders', $ctx)->filter([], 'due_at', 'DESC', 5000) as $r) {
            $id = (string) $r['type_id'];
            $out[$id] ??= ['total' => 0, 'upcoming' => 0];
            $out[$id]['total']++;
            if ((string) $r['due_at'] >= $now) {
                $out[$id]['upcoming']++;
            }
        }

        return $out;
    }

    private function uniqueName(TenantContext $ctx, string $name): string
    {
        $name = trim($name) !== '' ? trim($name) : 'Reminder';
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $candidate = $name;
        for ($i = 2; $rows->where(['name' => $candidate]) !== [] && $i < 100; $i++) {
            $candidate = mb_substr($name, 0, 120) . ' ' . $i;
        }

        return $candidate;
    }

    /**
     * Transfer keys compile into dialplan, so a change there needs Sync & Apply.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $before
     */
    private function markApplyIfTransfers(array $fields, ?array $before = null): void
    {
        $now = json_decode((string) $fields['keys_map'], true);
        $dests = static fn (array $keys): string => json_encode(array_map(
            static fn (array $k): array => [$k['key'] ?? '', $k['action'] ?? '', $k['dest'] ?? null],
            array_values(array_filter($keys, static fn (array $k): bool => ($k['action'] ?? '') === 'transfer')),
        )) ?: '';
        $after = $dests(is_array($now) ? $now : []);
        $prev = $before !== null ? $dests($before['keys'] ?? []) : '[]';
        if ($after !== $prev) {
            $this->apply->markPending();
        }
    }
}
