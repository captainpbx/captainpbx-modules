<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;

/**
 * Validates a reminder type (from a template, the wizard or an edit) and returns the stored shape.
 * Every error is keyed by the field the screen shows, so the message lands next to that field.
 */
final class TypeNormalizer
{
    public const BUILTIN_VARIABLES = ['first_name', 'name', 'due_date', 'due_time', 'due_weekday', 'business_name', 'callback_number'];
    public const VARIABLE_TYPES = ['text', 'number', 'money', 'date', 'time', 'phone'];
    public const ACTIONS = ['result', 'worklist', 'transfer', 'repeat'];
    public const CATEGORIES = ['healthcare', 'financial', 'service', 'staff', 'informational'];
    public const ATTENTION = ['cancelled', 'change_requested', 'needs_help', 'opted_out'];
    public const IDENTITY_MODES = ['none', 'press1', 'digits'];
    public const AMD_MODES = ['leave', 'hangup', 'ignore'];
    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed> columns for captainremind_types (JSON columns already encoded)
     */
    public function normalize(array $in): array
    {
        $e = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            $e['name'][] = 'required';
        } elseif (mb_strlen($name) > 128) {
            $e['name'][] = 'too_long';
        }
        $category = (string) ($in['category'] ?? 'service');
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'service';
        }
        $language = strtolower(trim((string) ($in['language'] ?? 'en')));
        if (preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $language) !== 1) {
            $language = 'en';
        }

        $variables = $this->variables($in['variables'] ?? [], $e);
        $script = $this->script(is_array($in['script'] ?? null) ? $in['script'] : [], $variables, $e);
        $keys = $this->keys($in['keys'] ?? [], $e);
        $outcomes = $this->outcomes($in['outcomes'] ?? [], $e);
        $schedule = $this->schedule($in['schedule'] ?? [], $e);
        $rules = $this->rules(is_array($in['rules'] ?? null) ? $in['rules'] : [], $in);

        if ($e !== []) {
            throw new ValidationException($e);
        }

        return [
            'name' => $name,
            'template_key' => isset($in['template_key']) ? substr((string) $in['template_key'], 0, 64) : null,
            'industry' => isset($in['industry']) ? substr((string) $in['industry'], 0, 32) : null,
            'category' => $category,
            'color' => isset($in['color']) && preg_match('/^[a-z-]{1,16}$/', (string) $in['color']) === 1 ? (string) $in['color'] : null,
            'language' => $language,
            'voice' => ($v = trim((string) ($in['voice'] ?? ''))) !== '' ? substr($v, 0, 64) : null,
            'caller_id' => ($c = preg_replace('/[^0-9+]/', '', (string) ($in['caller_id'] ?? '')) ?? '') !== '' ? substr($c, 0, 64) : null,
            'variables' => json_encode($variables, JSON_THROW_ON_ERROR),
            'script' => json_encode($script, JSON_THROW_ON_ERROR),
            'keys_map' => json_encode($keys, JSON_THROW_ON_ERROR),
            'outcomes' => json_encode($outcomes, JSON_THROW_ON_ERROR),
            'schedule' => json_encode($schedule, JSON_THROW_ON_ERROR),
            'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
            'paused' => !empty($in['paused']) ? 1 : 0,
        ];
    }

    /**
     * @param array<string, list<string>> $e
     * @return list<array<string, mixed>>
     */
    private function variables(mixed $raw, array &$e): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($raw) ? $raw : [] as $i => $v) {
            if (!is_array($v)) {
                continue;
            }
            $key = strtolower(trim((string) ($v['key'] ?? '')));
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1 || in_array($key, self::BUILTIN_VARIABLES, true) || isset($seen[$key])) {
                $e['variables.' . $i . '.key'][] = 'invalid';
                continue;
            }
            $seen[$key] = true;
            $type = (string) ($v['type'] ?? 'text');
            $out[] = [
                'key' => $key,
                'label' => mb_substr(trim((string) ($v['label'] ?? $key)) ?: $key, 0, 64),
                'type' => in_array($type, self::VARIABLE_TYPES, true) ? $type : 'text',
                'required' => !empty($v['required']),
                'example' => mb_substr(trim((string) ($v['example'] ?? '')), 0, 64),
                'help' => mb_substr(trim((string) ($v['help'] ?? '')), 0, 200),
            ];
        }
        if (count($out) > 10) {
            $e['variables'][] = 'too_many';
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $s
     * @param list<array<string, mixed>> $variables
     * @param array<string, list<string>> $e
     * @return array<string, mixed>
     */
    private function script(array $s, array $variables, array &$e): array
    {
        $text = static fn (string $k, int $max): string => mb_substr(trim((string) ($s[$k] ?? '')), 0, $max);
        $message = $text('message', 700);
        // Each spoken part is either a recording from the prompt library or text read by Captain AI.
        $prompt = static fn (mixed $v): ?string => is_string($v) && preg_match(self::ULID, $v) === 1 ? $v : null;
        $messagePrompt = $prompt($s['message_prompt_id'] ?? null);
        if ($message === '' && $messagePrompt === null) {
            $e['script.message'][] = 'required';
        }
        $known = array_merge(self::BUILTIN_VARIABLES, array_column($variables, 'key'));
        foreach (['message', 'machine', 'no_input'] as $field) {
            if (preg_match_all('/\{([a-z0-9_]+)\}/', $text($field, 700), $m) > 0) {
                foreach ($m[1] as $var) {
                    if (!in_array($var, $known, true)) {
                        $e['script.' . $field][] = 'unknown_variable:' . $var;
                    }
                }
            }
        }
        $identity = is_array($s['identity'] ?? null) ? $s['identity'] : [];
        $mode = (string) ($identity['mode'] ?? 'none');
        if (!in_array($mode, self::IDENTITY_MODES, true)) {
            $mode = 'none';
        }
        $idVar = (string) ($identity['variable'] ?? '');
        if ($mode === 'digits' && !in_array($idVar, array_column($variables, 'key'), true)) {
            $e['script.identity.variable'][] = 'required';
        }

        return [
            'message' => $message,
            'message_prompt_id' => $messagePrompt,
            // With a recorded message, the phone system can add the due date and time after it.
            'say_due_after' => $messagePrompt !== null && !empty($s['say_due_after']),
            'machine_prompt_id' => $prompt($s['machine_prompt_id'] ?? null),
            'no_input_prompt_id' => $prompt($s['no_input_prompt_id'] ?? null),
            'machine' => $text('machine', 400),
            'no_input' => $text('no_input', 300),
            'identity' => [
                'mode' => $mode,
                'variable' => $mode === 'digits' ? $idVar : '',
                'prompt' => mb_substr(trim((string) ($identity['prompt'] ?? '')), 0, 300),
                'fail' => mb_substr(trim((string) ($identity['fail'] ?? '')), 0, 300),
                'prompt_id' => $prompt($identity['prompt_id'] ?? null),
                'fail_prompt_id' => $prompt($identity['fail_prompt_id'] ?? null),
            ],
        ];
    }

    /**
     * @param array<string, list<string>> $e
     * @return list<array<string, mixed>>
     */
    private function keys(mixed $raw, array &$e): array
    {
        $out = [];
        $seen = [];
        $answers = 0;
        foreach (is_array($raw) ? $raw : [] as $i => $k) {
            if (!is_array($k)) {
                continue;
            }
            $digit = (string) ($k['key'] ?? '');
            if (preg_match('/^[0-9]$/', $digit) !== 1 || isset($seen[$digit])) {
                $e['keys.' . $i . '.key'][] = 'invalid';
                continue;
            }
            $seen[$digit] = true;
            $action = (string) ($k['action'] ?? 'result');
            if (!in_array($action, self::ACTIONS, true)) {
                $action = 'result';
            }
            $label = mb_substr(trim((string) ($k['label'] ?? '')), 0, 48);
            if ($label === '') {
                $e['keys.' . $i . '.label'][] = 'required';
            }
            $response = strtolower(trim((string) ($k['response'] ?? '')));
            if ($action !== 'repeat') {
                if ($response === '') {
                    $response = preg_replace('/[^a-z0-9]+/', '_', strtolower($label)) ?? '';
                    $response = trim($response, '_');
                }
                if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $response) !== 1) {
                    $e['keys.' . $i . '.response'][] = 'invalid';
                }
                $answers++;
            } else {
                $response = '';
            }
            $attention = (string) ($k['attention'] ?? '');
            if ($response === 'opted_out') {
                $attention = 'opted_out';
            }
            $dest = is_array($k['dest'] ?? null) ? $k['dest'] : null;
            if ($dest !== null) {
                $dest = [
                    'type' => substr((string) ($dest['type'] ?? ''), 0, 64),
                    'id' => isset($dest['id']) && is_string($dest['id']) && $dest['id'] !== '' ? $dest['id'] : null,
                    'arg' => isset($dest['arg']) && is_string($dest['arg']) && $dest['arg'] !== '' ? substr($dest['arg'], 0, 128) : null,
                ];
                if ($dest['type'] === '' || $dest['type'] === 'hangup') {
                    $dest = null;
                }
            }
            $out[] = [
                'key' => $digit,
                'label' => $label,
                'prompt' => mb_substr(trim((string) ($k['prompt'] ?? '')), 0, 200),
                'action' => $action,
                'response' => $response,
                'reply' => mb_substr(trim((string) ($k['reply'] ?? '')), 0, 300),
                'confirm_twice' => $action === 'result' && !empty($k['confirm_twice']),
                'confirm_prompt' => mb_substr(trim((string) ($k['confirm_prompt'] ?? '')), 0, 200),
                'attention' => in_array($attention, self::ATTENTION, true) ? $attention : null,
                'positive' => !empty($k['positive']) && $action !== 'repeat',
                'dest' => $action === 'transfer' ? $dest : null,
                'reply_prompt_id' => is_string($k['reply_prompt_id'] ?? null) && preg_match(self::ULID, $k['reply_prompt_id']) === 1 ? $k['reply_prompt_id'] : null,
                'confirm_prompt_id' => is_string($k['confirm_prompt_id'] ?? null) && preg_match(self::ULID, $k['confirm_prompt_id']) === 1 ? $k['confirm_prompt_id'] : null,
            ];
        }
        if ($answers === 0) {
            $e['keys'][] = 'need_answer_key';
        }

        return $out;
    }

    /**
     * @param array<string, list<string>> $e
     * @return list<array{key: string, label: string, success: bool}>
     */
    private function outcomes(mixed $raw, array &$e): array
    {
        $out = [];
        $seen = [];
        $success = false;
        foreach (is_array($raw) ? $raw : [] as $i => $o) {
            if (!is_array($o)) {
                continue;
            }
            $key = strtolower(trim((string) ($o['key'] ?? '')));
            $label = mb_substr(trim((string) ($o['label'] ?? '')), 0, 48);
            if ($key === '' && $label !== '') {
                $key = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)) ?? '', '_');
            }
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1 || isset($seen[$key]) || $label === '') {
                $e['outcomes.' . $i][] = 'invalid';
                continue;
            }
            $seen[$key] = true;
            $isSuccess = !$success && !empty($o['success']);
            $success = $success || $isSuccess;
            $out[] = ['key' => $key, 'label' => $label, 'success' => $isSuccess];
        }
        if ($out === []) {
            $e['outcomes'][] = 'required';
        } elseif (!$success) {
            $out[0]['success'] = true;
        }
        if (count($out) > 8) {
            $e['outcomes'][] = 'too_many';
        }

        return $out;
    }

    /**
     * @param array<string, list<string>> $e
     * @return list<array{offset_minutes: int, at: string|null}>
     */
    private function schedule(mixed $raw, array &$e): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $i => $step) {
            if (!is_array($step)) {
                continue;
            }
            $offset = (int) ($step['offset_minutes'] ?? 0);
            if ($offset < -43200 || $offset > 43200) {
                $e['schedule.' . $i][] = 'out_of_range';
                continue;
            }
            $at = trim((string) ($step['at'] ?? ''));
            if ($at !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at) !== 1) {
                $e['schedule.' . $i . '.at'][] = 'invalid';
                continue;
            }
            $out[] = ['offset_minutes' => $offset, 'at' => $at !== '' ? $at : null];
        }
        if ($out === []) {
            $e['schedule'][] = 'required';
        }
        if (count($out) > 5) {
            $e['schedule'][] = 'too_many';
        }
        usort($out, static fn (array $a, array $b): int => $a['offset_minutes'] <=> $b['offset_minutes']);

        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private function rules(array $r, array $in): array
    {
        $amd = (string) ($r['amd'] ?? 'leave');
        $recurrence = is_array($in['recurrence'] ?? null) ? $in['recurrence'] : (is_array($r['recurrence'] ?? null) ? $r['recurrence'] : null);
        if ($recurrence !== null) {
            $freq = (string) ($recurrence['freq'] ?? '');
            $recurrence = in_array($freq, ['daily', 'weekdays', 'weekly', 'monthly'], true)
                ? ['freq' => $freq, 'interval' => max(1, min(12, (int) ($recurrence['interval'] ?? 1)))]
                : null;
        }
        $esc = is_array($in['escalation'] ?? null) ? $in['escalation'] : (is_array($r['escalation'] ?? null) ? $r['escalation'] : []);
        $days = CaptainRemindSettingsService::days($r['window_days'] ?? [1, 2, 3, 4, 5]);

        return [
            'retries' => max(0, min(5, (int) ($r['retries'] ?? 2))),
            'retry_minutes' => max(5, min(1440, (int) ($r['retry_minutes'] ?? 60))),
            'amd' => in_array($amd, self::AMD_MODES, true) ? $amd : 'leave',
            'stop_when_confirmed' => !array_key_exists('stop_when_confirmed', $r) || !empty($r['stop_when_confirmed']),
            'window_days' => $days !== [] ? $days : [1, 2, 3, 4, 5],
            'window_start' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($r['window_start'] ?? '')) === 1 ? (string) $r['window_start'] : '10:00',
            'window_end' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($r['window_end'] ?? '')) === 1 ? (string) $r['window_end'] : '16:00',
            'ring_seconds' => max(15, min(90, (int) ($r['ring_seconds'] ?? 40))),
            'recurrence' => $recurrence,
            'escalation' => [
                'on_unreachable' => !empty($esc['on_unreachable']),
                'on_help' => !empty($esc['on_help']),
                'call_contact' => !empty($esc['call_contact']),
                'email' => !empty($esc['email']),
            ],
            'alert_on' => array_values(array_intersect(
                is_array($r['alert_on'] ?? null) ? $r['alert_on'] : ['cancelled', 'change_requested', 'needs_help'],
                self::ATTENTION,
            )),
        ];
    }
}
