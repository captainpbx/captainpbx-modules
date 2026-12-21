<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Config;

use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Telephony\VoicemailDialHints;

/**
 * Generates voicemail_captain.conf from enabled mailboxes (pin, quotas, options).
 * Sync & Apply writes it under the generate dir. PHP never writes /etc/asterisk.
 * Appliance voicemail.conf only #tryinclude that fragment (ISO overlay + captain-asterisk-init).
 */
final class VoicemailConfigProvider implements ConfigProvider
{
    /** Asterisk keeps the first value it reads in [general], so own settings go in front. */
    private const OWN_FIRST = "#tryinclude \"/var/lib/captainpbx/asterisk/voicemail_custom_general.conf\"\n";

    public function __construct(
        private readonly VoicemailDialHints $hints,
        private readonly VoicemailStorage $storage,
    ) {
    }

    public function fragments(): array
    {
        $bySlug = [];
        foreach ($this->hints->enabledMailboxes() as $box) {
            $bySlug[$box['tenant_slug']][] = $box;
        }
        if ($bySlug === []) {
            return [
                new ConfigFragment(
                    'voicemail_captain.conf',
                    "; CaptainPBX voicemail — no enabled mailboxes\n[general]\n" . self::OWN_FIRST . "format=wav\nattach=no\npollmailboxes=yes\npollfreq=15\nmoveheard=yes\n",
                    'voicemail',
                ),
            ];
        }
        $out = "[general]\n" . self::OWN_FIRST;
        $out .= "format=wav\n";
        $out .= "attach=no\n";
        $out .= "pollmailboxes=yes\n";
        $out .= "pollfreq=15\n";
        $out .= "moveheard=yes\n";
        $out .= "maxmsg=100\n";
        $out .= "maxsecs=180\n";
        $out .= "minsecs=0\n";
        $out .= "maxsilence=10\n";
        $out .= "skipms=3000\n";
        $out .= "maxgreet=60\n";
        $out .= "\n";
        foreach ($bySlug as $slug => $boxes) {
            $ctx = $this->storage->asteriskContext($slug);
            $out .= '[' . $ctx . "]\n";
            foreach ($boxes as $box) {
                $o = is_array($box['options'] ?? null) ? $box['options'] : [];
                $opts = [
                    'attach=no',
                    'delete=no',
                    'maxmsg=' . max(1, (int) $box['max_messages']),
                    'maxsecs=' . max(1, (int) $box['max_message_secs']),
                    'minsecs=' . max(0, (int) ($o['min_secs'] ?? 0)),
                ];
                if (!empty($o['say_caller_id'])) {
                    $opts[] = 'saycid=yes';
                } else {
                    $opts[] = 'saycid=no';
                }
                $opts[] = !empty($o['play_envelope']) || !array_key_exists('play_envelope', $o)
                    ? 'envelope=yes'
                    : 'envelope=no';
                if (!empty($o['say_duration']) || !array_key_exists('say_duration', $o)) {
                    $opts[] = 'sayduration=yes';
                    $opts[] = 'saydurationm=' . max(1, (int) ($o['say_duration_min_minutes'] ?? 2));
                } else {
                    $opts[] = 'sayduration=no';
                }
                $opts[] = !empty($o['review_before_save']) ? 'review=yes' : 'review=no';
                $opts[] = !empty($o['move_heard']) || !array_key_exists('move_heard', $o)
                    ? 'moveheard=yes'
                    : 'moveheard=no';
                $opts[] = !empty($o['operator_escape']) ? 'operator=yes' : 'operator=no';
                $opts[] = !empty($o['temp_greeting_warn']) || !array_key_exists('temp_greeting_warn', $o)
                    ? 'tempgreetwarn=yes'
                    : 'tempgreetwarn=no';
                $opts[] = !empty($o['force_greeting']) ? 'forcegreetings=yes' : 'forcegreetings=no';
                $opts[] = !empty($o['next_after_cmd']) ? 'nextaftercmd=yes' : 'nextaftercmd=no';
                $opts[] = 'maxgreet=' . max(1, (int) ($o['max_greet'] ?? 60));
                $vol = (float) ($o['volgain'] ?? 0);
                if ($vol != 0.0) {
                    $opts[] = 'volgain=' . $vol;
                }
                $maxSilence = (int) ($o['max_silence'] ?? 10);
                if ($maxSilence > 0) {
                    $opts[] = 'maxsilence=' . $maxSilence;
                }
                $skipMs = (int) ($o['skip_ms'] ?? 3000);
                if ($skipMs > 0) {
                    $opts[] = 'skipms=' . $skipMs;
                }
                $name = $this->safeName((string) $box['display_name']);
                $pin = preg_replace('/\D+/', '', (string) $box['pin']) ?: '0000';
                $out .= $box['number'] . ' => ' . $pin . ',' . $name . ',,,' . implode('|', $opts) . "\n";
            }
            $out .= "\n";
        }

        return [new ConfigFragment('voicemail_captain.conf', $out, 'voicemail')];
    }

    private function safeName(string $name): string
    {
        $name = str_replace([',', '|', "\n", "\r"], ' ', $name);
        $name = trim($name);

        return $name !== '' ? $name : 'Mailbox';
    }
}
