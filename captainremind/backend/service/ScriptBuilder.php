<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Config\CaptainRemindDestinationDialplanProvider;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\CallRequest;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachSpeech;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;

/**
 * Turns a reminder type plus one reminder's values into the texts the person hears, renders them
 * with the tenant's voice, and packs everything into a CallRequest for the engine.
 */
final class ScriptBuilder
{
    public function __construct(
        private readonly OutreachSpeech $speech,
        private readonly TenantLookup $tenants,
        private readonly PromptLookup $prompts,
        private readonly DestinationRegistry $destinations,
    ) {
    }


    /**
     * Values every script can use, for one reminder.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $custom
     * @return array<string, string>
     */
    public function values(array $settings, string $contactName, string $dueAtUtc, string $timezone, string $language, array $custom): array
    {
        try {
            $tz = new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
        }
        $due = (new DateTimeImmutable($dueAtUtc . ' UTC'))->setTimezone($tz);
        $name = trim($contactName);
        $first = $name !== '' ? (preg_split('/\s+/', $name)[0] ?? $name) : '';
        $out = [
            'name' => $name,
            'first_name' => $first,
            'due_date' => $this->formatDate($due, $language),
            'due_time' => $this->formatTime($due, $language),
            'due_weekday' => $this->format($due, $language, 'EEEE'),
            'business_name' => trim((string) ($settings['business_name'] ?? '')),
            // Internal: used by recorded messages to speak the date and time with system sounds.
            '_due_local' => $due->format('Y-m-d H:i:s e'),
            'callback_number' => self::spokenNumber((string) ($settings['callback_number'] ?? '')),
        ];
        foreach ($custom as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $k) === 1 && !isset($out[$k])) {
                $out[$k] = trim((string) (is_scalar($v) ? $v : ''));
            }
        }

        return $out;
    }

    /** Sample values for previews and test calls. @return array<string, string> */
    public function sampleValues(array $type, array $settings, string $timezone): array
    {
        $custom = [];
        foreach ($type['variables'] ?? [] as $v) {
            $custom[(string) $v['key']] = (string) (($v['example'] ?? '') !== '' ? $v['example'] : $v['label']);
        }
        $due = (new DateTimeImmutable('tomorrow 10:30', new DateTimeZone($timezone !== '' ? $timezone : 'UTC')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return $this->values($settings, 'Alex Morgan', $due, $timezone, (string) ($type['language'] ?? 'en'), $custom);
    }

    /**
     * Every sentence of the call, with variables filled in.
     *
     * @param array<string, mixed> $type public type shape
     * @param array<string, string> $values
     * @return array{main: string, menu: string, machine: string, no_input: string, gate: string, gate_fail: string, replies: array<string, string>, confirms: array<string, string>}
     */
    public function texts(array $type, array $values): array
    {
        $script = $type['script'] ?? [];
        $identity = $script['identity'] ?? ['mode' => 'none'];
        $message = (string) ($script['message'] ?? '');
        if (($identity['mode'] ?? 'none') === 'none' && !str_contains($message, '{first_name}') && !str_contains($message, '{name}')) {
            $message = 'Hello {first_name}. ' . $message;
        }
        $menu = [];
        $replies = [];
        $confirms = [];
        foreach ($type['keys'] ?? [] as $k) {
            if ((string) ($k['prompt'] ?? '') !== '') {
                $menu[] = (string) $k['prompt'];
            }
            $digit = (string) $k['key'];
            $reply = (string) ($k['reply'] ?? '');
            if ($reply === '' && ($k['action'] ?? '') === 'transfer' && empty($k['dest'])) {
                $reply = 'Thank you. We will call you back soon. Goodbye.';
            }
            if ($reply !== '') {
                $replies[$digit] = $this->fill($reply, $values);
            }
            if (!empty($k['confirm_twice'])) {
                $confirms[$digit] = $this->fill((string) (($k['confirm_prompt'] ?? '') !== '' ? $k['confirm_prompt'] : 'To confirm, press ' . $digit . ' again.'), $values);
            }
        }

        return [
            'main' => $this->fill($message, $values),
            'menu' => $this->fill(implode(' ', $menu), $values),
            'machine' => $this->fill((string) ($script['machine'] ?? ''), $values),
            'no_input' => $this->fill((string) ($script['no_input'] ?? ''), $values),
            'gate' => $this->fill((string) ($identity['prompt'] ?? ''), $values),
            'gate_fail' => $this->fill((string) ($identity['fail'] ?? ''), $values),
            'replies' => $replies,
            'confirms' => $confirms,
        ];
    }

    /**
     * @param array<string, mixed> $type public type shape
     * @param array<string, mixed> $settings
     * @param array<string, string> $values
     */
    public function request(
        TenantContext $ctx,
        array $type,
        array $settings,
        array $values,
        string $tag,
        string $number,
        string $dialKind,
        string $timezone,
        bool $isTest,
    ): CallRequest {
        $voice = $this->voiceFor($type, $settings);
        $texts = $this->texts($type, $values);
        $script = $type['script'] ?? [];
        /*
         * Every spoken part: its recording when one is set, otherwise the text read by Captain AI.
         * A required part that cannot be played holds the call instead of playing half a message.
         */
        $audio = function (?string $promptId, string $text, bool $required) use ($ctx, $voice): array {
            $path = null;
            if ($promptId !== null && $promptId !== '') {
                $path = $this->prompts->playbackPath($ctx, $promptId);
            } elseif (trim($text) !== '') {
                $path = $this->speech->render($ctx, $text, $voice);
            }
            if ($path === null) {
                if ($required) {
                    throw new VoiceNotReady();
                }

                return [];
            }

            return [$path];
        };
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $keys = [];
        foreach ($type['keys'] ?? [] as $k) {
            $digit = (string) $k['key'];
            $action = (string) $k['action'];
            $entry = ['action' => 'result', 'result' => (string) $k['response'], 'reply' => $audio($k['reply_prompt_id'] ?? null, $texts['replies'][$digit] ?? '', false)];
            if ($action === 'repeat') {
                $entry = ['action' => 'repeat'];
            } elseif ($action === 'transfer' && !empty($k['dest']) && $slug !== '') {
                $entry['action'] = 'transfer';
                $dest = is_array($k['dest']) ? $k['dest'] : [];
                $ref = new DestinationRef((string) ($dest['type'] ?? 'hangup'), isset($dest['id']) && is_string($dest['id']) ? $dest['id'] : null, isset($dest['arg']) && is_string($dest['arg']) ? $dest['arg'] : null);
                $lines = $this->destinations->compileOrHangup($ctx, $ref);
                $fallbackExten = CaptainRemindDestinationDialplanProvider::exten((string) ($type['id'] ?? 'draft'), $digit);
                $fallbackCtx = CaptainRemindDestinationDialplanProvider::context($slug);
                $entry['target'] = $fallbackCtx . '^' . $fallbackExten . '^1';
                $entry['xfer'] = $fallbackExten . '@' . $fallbackCtx;
                if (isset($lines[0]) && preg_match('/^Goto\(([^,]+),([^,]+),(\d+)\)$/', trim((string) $lines[0]), $m) === 1) {
                    $entry['target'] = $m[1] . '^' . $m[2] . '^' . $m[3];
                    $entry['xfer'] = $m[2] . '@' . $m[1];
                }
            } elseif (!empty($k['confirm_twice'])) {
                $entry['action'] = 'confirm';
                $entry['confirm'] = $audio($k['confirm_prompt_id'] ?? null, $texts['confirms'][$digit] ?? '', true);
            }
            $keys[$digit] = $entry;
        }
        $identity = $script['identity'] ?? ['mode' => 'none'];
        $gate = null;
        $gatePlay = fn (): array => $audio($identity['prompt_id'] ?? null, $texts['gate'], true);
        $gateFail = fn (): array => $audio($identity['fail_prompt_id'] ?? null, $texts['gate_fail'], false);
        if (($identity['mode'] ?? 'none') === 'press1') {
            $gate = ['expect' => '1', 'play' => $gatePlay(), 'fail' => $gateFail()];
        } elseif (($identity['mode'] ?? 'none') === 'digits') {
            $expect = preg_replace('/\D/', '', $values[(string) ($identity['variable'] ?? '')] ?? '') ?? '';
            if ($expect !== '' && strlen($expect) <= 8) {
                $gate = ['expect' => $expect, 'play' => $gatePlay(), 'fail' => $gateFail()];
            }
        }
        // A recorded message already tells people which keys to press; a spoken one gets the key list read after it.
        $messagePrompt = (string) ($script['message_prompt_id'] ?? '');
        $main = $audio($messagePrompt !== '' ? $messagePrompt : null, $texts['main'], true);
        if ($messagePrompt !== '' && !empty($script['say_due_after'])) {
            $due = new DateTimeImmutable((string) ($values['_due_local'] ?? 'now'));
            $main = [...$main, ...SystemSounds::date($due), ...SystemSounds::time($due)];
        }
        $menu = $messagePrompt !== '' ? [] : $audio(null, $texts['menu'], false);
        $rules = $type['rules'] ?? [];
        $amd = (string) ($rules['amd'] ?? 'leave');
        // Desk phones trip AMD as a machine, so the person hears the old voicemail clip
        // instead of the message they just configured. Live PSTN still checks.
        if ($dialKind === 'extension') {
            $amd = 'ignore';
        }
        $machine = ['mode' => $amd, 'play' => $amd !== 'leave' ? [] : $audio($script['machine_prompt_id'] ?? null, $texts['machine'], false)];
        if ($amd === 'leave' && $machine['play'] === []) {
            $machine['mode'] = 'hangup';
        }
        $days = $rules['window_days'] ?? $settings['window_days'] ?? [1, 2, 3, 4, 5];
        $start = max((string) ($rules['window_start'] ?? '09:00'), (string) ($settings['window_start'] ?? '09:00'));
        $end = min((string) ($rules['window_end'] ?? '19:00'), (string) ($settings['window_end'] ?? '19:00'));
        $settingsDays = $settings['window_days'] ?? [1, 2, 3, 4, 5, 6, 7];
        $days = array_values(array_intersect($days, $settingsDays));

        return new CallRequest(
            tenantId: $ctx->tenantId(),
            tag: $tag,
            number: $number,
            dialKind: $dialKind,
            callerId: ($type['caller_id'] ?? '') !== '' ? (string) $type['caller_id'] : ((string) ($settings['caller_id'] ?? '') ?: null),
            callerName: mb_substr((string) ($settings['business_name'] ?? ''), 0, 40),
            language: substr((string) ($type['language'] ?? 'en'), 0, 2),
            main: $main,
            menu: $menu,
            keys: $keys,
            noInput: $audio($script['no_input_prompt_id'] ?? null, $texts['no_input'], false),
            gate: $gate,
            machine: $machine,
            isTest: $isTest,
            window: ['timezone' => $timezone, 'days' => $days, 'start' => $start, 'end' => $end],
            dailyCap: (int) ($settings['daily_cap'] ?? 1),
            allowInternational: !empty($settings['allow_international']),
            homeCountryCode: (string) ($settings['home_country_code'] ?? '') ?: null,
            ringSeconds: (int) ($rules['ring_seconds'] ?? 40),
        );
    }

    /** @param array<string, mixed> $type @param array<string, mixed> $settings */
    public function voiceFor(array $type, array $settings): string
    {
        $voices = $this->speech->voices();
        $ids = array_column($voices, 'id');
        foreach ([(string) ($type['voice'] ?? ''), (string) ($settings['default_voice'] ?? '')] as $want) {
            if ($want !== '' && in_array($want, $ids, true)) {
                return $want;
            }
        }
        $lang = substr((string) ($type['language'] ?? 'en'), 0, 2);
        foreach ($voices as $v) {
            if (($v['language'] ?? '') === $lang) {
                return (string) $v['id'];
            }
        }

        return (string) ($ids[0] ?? '');
    }

    /** @param array<string, string> $values */
    public function fill(string $text, array $values): string
    {
        // Drop "with {provider}", "at {location}" etc. when the value is empty, so the sentence still reads well.
        $text = preg_replace_callback(
            '/\s*,?\s*\b(with|at|for|in|on)\s+\{([a-z0-9_]+)\}/u',
            static fn (array $m): string => trim((string) ($values[$m[2]] ?? '')) === '' ? '' : $m[0],
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/\{([a-z0-9_]+)\}/',
            static fn (array $m): string => (string) ($values[$m[1]] ?? ''),
            $text,
        ) ?? $text;
        $text = preg_replace('/\s+([,.!?])/u', '$1', $text) ?? $text;

        return trim(preg_replace('/\s{2,}/u', ' ', $text) ?? $text);
    }

    /** "02079460000" → "0207, 946, 0000" so speech reads it digit by digit with natural pauses. */
    public static function spokenNumber(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }
        $groups = str_split($digits, strlen($digits) > 7 ? 4 : 3);

        return implode(', ', array_map(static fn (string $g): string => implode(' ', str_split($g)), $groups));
    }

    private function formatDate(DateTimeImmutable $d, string $language): string
    {
        return $this->format($d, $language, str_starts_with($language, 'en') ? 'EEEE, MMMM d' : 'EEEE d MMMM');
    }

    private function formatTime(DateTimeImmutable $d, string $language): string
    {
        if (str_starts_with($language, 'en')) {
            return $d->format('i') === '00' ? $d->format('g A') : $d->format('g:i A');
        }

        return $this->format($d, $language, 'HH:mm');
    }

    private function format(DateTimeImmutable $d, string $language, string $pattern): string
    {
        if (class_exists(IntlDateFormatter::class)) {
            $f = new IntlDateFormatter($language !== '' ? $language : 'en', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $d->getTimezone(), null, $pattern);
            $out = $f->format($d);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }

        return $d->format('l, F j');
    }
}
