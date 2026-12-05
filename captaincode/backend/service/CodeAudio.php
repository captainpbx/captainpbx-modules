<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\SpeechUsageSource;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

/**
 * Everything Captain Code says. Captain AI audio is made when a code or location is saved (never while
 * an emergency is running) and kept as files Asterisk plays. A message is split at {location} and
 * {department} so each part is made once; each location's name is made once. When Captain AI is not
 * available, recordings and Asterisk's own sounds are used, so a code never fails for lack of speech.
 */
final class CodeAudio
{
    /** Fixed phrases, with the built-in Asterisk sound used when no clip exists. */
    public const PHRASES = [
        'confirm' => ['To send this emergency code, press {confirm}. To cancel, press {cancel}.', 'beep'],
        'location' => ['Enter the room or location number, then press the hash key.', 'beep'],
        'invalid_location' => ['That location number is not known. Please try again.', 'invalid'],
        'activated' => ['Emergency code sent. Help is on the way.', 'beep&auth-thankyou'],
        'already_active' => ['This emergency code is already active. Your call has been added.', 'beep&auth-thankyou'],
        'cancelled' => ['Cancelled. No alert was sent.', 'vm-goodbye'],
        'disabled' => ['This emergency code is turned off.', 'ss-noservice'],
        'refused' => ['This phone is not allowed to call this emergency code.', 'ss-noservice'],
        'respond' => ['Press 1 if you are responding. Press 2 if you cannot. Press 9 to hear the message again.', 'beep'],
        'thanks' => ['Thank you.', 'auth-thankyou'],
        'drill' => ['This is a test.', ''],
    ];

    public function __construct(
        private readonly SpeechSynthesizer $speech,
        private readonly TenantMediaPaths $paths,
        private readonly RecordsFactory $factory,
        private readonly PromptLookup $prompts,
        private readonly CodeSettings $settings,
    ) {
    }

    public function available(TenantContext $ctx): bool
    {
        return $this->speech->available((string) $ctx->tenantId());
    }

    /** @return list<array{id: string, label: string, language: string, gender?: string}> */
    public function voices(): array
    {
        return $this->speech->voices();
    }

    /**
     * The message as a list of parts: literal text, or the caller's location / its department.
     *
     * @param array<string, mixed> $row
     * @return list<array{kind: string, text?: string}>
     */
    public function parts(TenantContext $ctx, array $row, string $which = 'message'): array
    {
        $text = (string) ($which === 'allclear' ? ($row['allclear_text'] ?? '') : ($row['message_text'] ?? ''));
        if (trim($text) === '' && $which === 'allclear') {
            $text = (string) $row['name'] . ', {location}, all clear.';
        }
        $s = $this->settings->get($ctx);
        $text = strtr($text, [
            '{code_name}' => (string) $row['name'],
            '{organization_name}' => (string) ($s['organization_name'] ?? ''),
            '{hospital_name}' => (string) ($s['organization_name'] ?? ''), // older text
        ]);
        $out = [];
        foreach (preg_split('/(\{location\}|\{department\})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            if ($piece === '{location}') {
                $out[] = ['kind' => 'location'];
            } elseif ($piece === '{department}') {
                $out[] = ['kind' => 'department'];
            } elseif (trim($piece, " \t\n.,;:") !== '') {
                $out[] = ['kind' => 'text', 'text' => trim($piece)];
            }
        }

        return $out;
    }

    /** Make Captain AI audio for a code's announcement and all-clear. Failures are fine (fallbacks). */
    public function prepareCode(TenantContext $ctx, array $row): void
    {
        foreach (['message', 'allclear'] as $which) {
            foreach ($this->parts($ctx, $row, $which) as $p) {
                if ($p['kind'] === 'text') {
                    $this->render($ctx, (string) $p['text'], $this->voice($ctx, $row));
                }
            }
        }
        foreach (self::PHRASES as $key => [$text]) {
            $this->render($ctx, $this->phraseText($key, $row), $this->voice($ctx, $row));
        }
    }

    /** @param array<string, mixed> $loc */
    public function prepareLocation(TenantContext $ctx, array $loc): void
    {
        $voice = $this->voice($ctx, []);
        $this->render($ctx, (string) $loc['name'], $voice);
        if (trim((string) ($loc['department'] ?? '')) !== '') {
            $this->render($ctx, (string) $loc['department'], $voice);
        }
    }

    /** @param array<string, mixed> $row */
    public function messageReady(TenantContext $ctx, array $row): bool
    {
        if (($row['message_prompt_id'] ?? null) !== null && $this->prompts->playbackPath($ctx, (string) $row['message_prompt_id']) !== null) {
            return true;
        }
        $parts = $this->parts($ctx, $row);
        if ($parts === []) {
            return false;
        }
        foreach ($parts as $p) {
            if ($p['kind'] === 'text' && $this->clip($ctx, (string) $p['text'], $this->voice($ctx, $row)) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Playback items for the dialplan: files, or a marker for the location / department.
     *
     * @param array<string, mixed> $row
     * @return list<array{kind: string, file?: string}>
     */
    public function playback(TenantContext $ctx, array $row, string $which = 'message'): array
    {
        $promptId = $which === 'allclear' ? ($row['allclear_prompt_id'] ?? null) : ($row['message_prompt_id'] ?? null);
        if ($promptId !== null) {
            $path = $this->prompts->playbackPath($ctx, (string) $promptId);
            if ($path !== null) {
                $items = [['kind' => 'file', 'file' => $path]];
                if ($which === 'message' && (string) $row['ask_location'] !== 'off') {
                    $items[] = ['kind' => 'location'];
                }

                return $items;
            }
        }
        $items = [];
        foreach ($this->parts($ctx, $row, $which) as $p) {
            if ($p['kind'] !== 'text') {
                $items[] = ['kind' => $p['kind']];
                continue;
            }
            $file = $this->clip($ctx, (string) $p['text'], $this->voice($ctx, $row));
            if ($file !== null) {
                $items[] = ['kind' => 'file', 'file' => $file];
            }
        }
        if ($items === []) {
            $items[] = ['kind' => 'file', 'file' => 'beep'];
        }

        return $items;
    }

    /** A fixed phrase as a playable file: the clip, else Asterisk's own sound. */
    public function phrase(TenantContext $ctx, string $key, array $row = []): string
    {
        $clip = $this->clip($ctx, $this->phraseText($key, $row), $this->voice($ctx, $row));

        return $clip ?? (self::PHRASES[$key][1] ?? 'beep');
    }

    public function promptPath(TenantContext $ctx, string $promptId): ?string
    {
        return $this->prompts->playbackPath($ctx, $promptId);
    }

    public function locationClip(TenantContext $ctx, string $text): ?string
    {
        return trim($text) === '' ? null : $this->clip($ctx, $text, $this->voice($ctx, []));
    }

    /** Text with key names filled in (e.g. "press 1"). */
    public function phraseText(string $key, array $row = []): string
    {
        $text = self::PHRASES[$key][0] ?? '';
        $name = static fn (string $k): string => $k === '*' ? 'star' : ($k === '#' ? 'hash' : $k);

        return strtr($text, [
            '{confirm}' => $name((string) ($row['confirm_key'] ?? '1')),
            '{cancel}' => $name((string) ($row['cancel_key'] ?? '*')),
        ]);
    }

    /** Existing clip (path without extension) or null. Renders when Captain AI is available. */
    public function clip(TenantContext $ctx, string $text, string $voice): ?string
    {
        return $this->render($ctx, $text, $voice);
    }

    private function render(TenantContext $ctx, string $text, string $voice): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return null;
        }
        $hash = substr(hash('sha256', $voice . "\n" . $text), 0, 40);
        $dir = $this->paths->ensureDir($this->paths->tenantRoot((string) $ctx->tenantId()) . '/captaincode/speech');
        $wav = $dir . '/' . $hash . '.wav';
        if (is_file($wav)) {
            return substr($wav, 0, -4);
        }
        if (!$this->speech->available((string) $ctx->tenantId())) {
            return null;
        }
        try {
            $speech = $this->speech instanceof SpeechUsageSource ? $this->speech->forSource('captaincode', 'speech_clip', $hash) : $this->speech;
            if (!$speech->synthesize((string) $ctx->tenantId(), $text, $voice, $wav)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $this->paths->allowAsteriskPlayback($wav);
        $rows = $this->factory->tenant('captaincode_audio', $ctx);
        if ($rows->where(['hash' => $hash]) === []) {
            $rows->insert(['hash' => $hash, 'voice' => substr($voice, 0, 64), 'path' => $wav, 'chars' => mb_strlen($text)]);
        }

        return substr($wav, 0, -4);
    }

    /** Captain AI's own default voice; there is no voice setting (whatever audio is set is played). */
    private function voice(TenantContext $ctx, array $row): string
    {
        return '';
    }
}
