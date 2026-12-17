<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\CallNoteProvider;

/** Shows what the voice agent learned in the call's details. */
final class AgentNotes implements CallNoteProvider
{
    private const REASONS = [
        'transfer' => 'transferred by the agent',
        'done' => 'the caller was finished',
        'caller_hung_up' => 'the caller hung up',
        'agent_blocked' => 'the agent ended the call by its rules',
        'abuse' => 'blocked by the agent',
        'off_topic' => 'the caller stayed off topic',
        'trick' => 'the caller tried to change the rules',
        'threat' => 'the caller made a threat',
        'spam' => 'a recorded message or sales robot',
        'blocked_word' => 'the caller used a blocked word',
        'no_speech' => 'the caller said nothing',
        'too_long' => 'the call reached its time limit',
        'minutes_used' => 'the monthly minutes ran out',
        'vendor_error' => 'the AI service failed',
        'vendor_slow' => 'the AI service was too slow',
        'too_slow' => 'the AI answered too slowly several times',
        'bridge_lost' => 'the agent service stopped',
        'bridge_down' => 'the agent service did not answer',
        'bridge_slow' => 'this server was too slow to start the agent',
        'bridge_old' => 'the agent service is too old',
        'full' => 'the agent service had no free place',
        'busy' => 'the organization already had its most agent calls',
        'limit' => 'the monthly minutes were used up',
        'no_vendor' => 'no AI service was set up',
        'agent_off' => 'the agent was switched off',
        'blocked_number' => 'the number is on the block list',
        'repeat_calls' => 'the number called too often',
    ];

    private const AFTER = [
        'answered' => 'a person answered',
        'voicemail' => 'the caller reached voicemail',
        'missed' => 'nobody answered',
        'left' => 'the caller hung up first',
    ];

    public function __construct(private readonly AgentSessions $sessions)
    {
    }

    public function notes(TenantContext $context, array $linkedids): array
    {
        $out = [];
        foreach ($this->sessions->forCalls($context, $linkedids) as $r) {
            $lines = array_filter([
                (string) $r['caller_name'] !== '' ? 'Caller: ' . $r['caller_name'] : '',
                (string) $r['topic'] !== '' ? 'About: ' . $r['topic'] : '',
                ($r['urgency'] ?? '') === 'high' ? 'Urgent' : '',
                (string) ($r['summary'] ?? ''),
                (int) ($r['history_calls'] ?? 0) > 0 ? 'Earlier calls used: ' . $r['history_calls'] : '',
                AgentQuality::line($r),
                isset(self::AFTER[$r['after_result'] ?? '']) ? 'After the agent: ' . self::AFTER[$r['after_result']] : '',
                'Ended: ' . self::ending($r) . ' · AI time ' . intdiv((int) $r['seconds'], 60) . ':' . sprintf('%02d', (int) $r['seconds'] % 60),
            ]);
            $out[] = [
                'id' => (string) $r['id'],
                'occurred_at' => (string) $r['ended_at'],
                'type' => 'ai_summary',
                'label' => 'AI summary · ' . $r['agent_name'],
                'text' => implode("\n", $lines),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $r */
    public static function ending(array $r): string
    {
        return self::REASONS[(string) $r['reason']] ?? str_replace('_', ' ', (string) $r['reason']);
    }
}
