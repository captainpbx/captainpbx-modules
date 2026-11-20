<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Events\DomainEvent;

/**
 * Public events apps can receive: stable product names with a short description and an example.
 * Internal events (call log, AMI, product events) are mapped here; nothing internal is passed through.
 */
final class EventCatalog
{
    public const EVENTS = [
        'call.started' => ['Calls', 'A new call started (first leg).', ['call_id' => '1763600000.101', 'from' => '07700900123', 'to' => '1001', 'direction' => 'inbound']],
        'call.ringing' => ['Calls', 'An extension is ringing for a call.', ['call_id' => '1763600000.101', 'extension' => '1001', 'from' => '07700900123']],
        'call.answered' => ['Calls', 'A leg of the call was answered.', ['call_id' => '1763600000.101', 'leg_id' => '1763600000.102', 'extension' => '1001']],
        'call.held' => ['Calls', 'A party put the call on hold.', ['call_id' => '1763600000.101', 'leg_id' => '1763600000.102']],
        'call.resumed' => ['Calls', 'The call came off hold.', ['call_id' => '1763600000.101', 'leg_id' => '1763600000.102']],
        'call.transferred' => ['Calls', 'The call was transferred.', ['call_id' => '1763600000.101', 'kind' => 'blind', 'to' => '1002']],
        'call.parked' => ['Calls', 'The call was parked.', ['call_id' => '1763600000.101', 'slot' => '701']],
        'call.dtmf' => ['Calls', 'A key was pressed during the call.', ['call_id' => '1763600000.101', 'leg_id' => '1763600000.101', 'digit' => '5']],
        'call.ended' => ['Calls', 'The whole call ended (all legs).', ['call_id' => '1763600000.101']],
        'cdr.completed' => ['Call history', 'The final call record is ready.', ['call_id' => '1763600000.101', 'from' => '07700900123', 'to' => '1001', 'direction' => 'inbound', 'started_at' => '2026-11-20T10:00:00Z', 'answered_at' => '2026-11-20T10:00:04Z', 'ended_at' => '2026-11-20T10:02:10Z', 'duration' => 130, 'talk_seconds' => 126, 'result' => 'ANSWERED', 'recording' => true]],
        'voicemail.deposited' => ['Voicemail', 'A new voicemail was left.', ['message_id' => '01J…', 'extension' => '1001', 'from' => '07700900123', 'seconds' => 23]],
        'queue.caller_joined' => ['Queues', 'A caller joined a queue.', ['call_id' => '1763600000.101', 'queue' => 'Sales', 'position' => 2]],
        'queue.caller_left' => ['Queues', 'A caller left a queue (answered or moved on).', ['call_id' => '1763600000.101', 'queue' => 'Sales']],
        'queue.caller_abandoned' => ['Queues', 'A caller hung up while waiting in a queue.', ['call_id' => '1763600000.101', 'queue' => 'Sales', 'waited_seconds' => 48]],
        'agent.pause_changed' => ['Queues', 'An agent paused or unpaused.', ['queue' => 'Sales', 'agent' => '1001', 'reason' => 'Lunch']],
        'code.activated' => ['Captain Code', 'An emergency code was called.', ['incident_activation' => '1763600000101', 'code_id' => '01J…', 'location' => '412', 'extension' => '1001']],
        'code.response' => ['Captain Code', 'Someone answered an emergency call-out on the keypad.', ['incident_activation' => '1763600000101', 'kind' => 'responding', 'who' => '1002']],
        'media_stream.started' => ['Live audio', 'Live call audio started streaming to an app.', ['call_id' => '1763600000.101', 'stream_id' => 'ms_5f2…', 'mode' => 'listen']],
        'media_stream.stopped' => ['Live audio', 'Live call audio stopped.', ['call_id' => '1763600000.101', 'stream_id' => 'ms_5f2…', 'seconds' => 125]],
        'app.test' => ['Apps', 'A test event sent from the Captain Connect screen.', ['message' => 'This is a test event from Captain Connect.']],
    ];

    public function has(string $type): bool
    {
        return isset(self::EVENTS[$type]);
    }

    /** @return list<array{type: string, group: string, description: string, example: array<string, mixed>}> */
    public function all(): array
    {
        $out = [];
        foreach (self::EVENTS as $type => [$group, $desc, $example]) {
            $out[] = ['type' => $type, 'group' => $group, 'description' => $desc, 'example' => $example];
        }

        return $out;
    }

    /**
     * Internal event → public event (type, call id, data), or null when it is not public.
     *
     * @return array{type: string, call_id: ?string, data: array<string, mixed>}|null
     */
    public function fromDomain(DomainEvent $e): ?array
    {
        $p = $e->payload;
        $call = (string) ($p['linkedid'] ?? '') !== '' ? (string) $p['linkedid'] : null;
        $leg = (string) ($p['uniqueid'] ?? '');
        $chan = (string) ($p['channel'] ?? '');
        $ext = self::extension($chan);
        if ($e->source === 'cel') {
            return match ($e->type) {
                'call.started' => $leg !== '' && $leg === $call && !str_starts_with($chan, 'Local/')
                    ? ['type' => 'call.started', 'call_id' => $call, 'data' => ['call_id' => $call, 'from' => (string) ($p['cid_num'] ?? ''), 'to' => (string) ($p['exten'] ?? ''), 'direction' => self::direction((string) ($p['context'] ?? ''))]]
                    : ($ext !== null && $leg !== $call ? ['type' => 'call.ringing', 'call_id' => $call, 'data' => ['call_id' => $call, 'leg_id' => $leg, 'extension' => $ext, 'from' => (string) ($p['cid_num'] ?? '')]] : null),
                'call.answered' => str_starts_with($chan, 'Local/') ? null : ['type' => 'call.answered', 'call_id' => $call, 'data' => ['call_id' => $call, 'leg_id' => $leg, 'extension' => $ext]],
                'call.hold' => ['type' => 'call.held', 'call_id' => $call, 'data' => ['call_id' => $call, 'leg_id' => $leg]],
                'call.unhold' => ['type' => 'call.resumed', 'call_id' => $call, 'data' => ['call_id' => $call, 'leg_id' => $leg]],
                'call.blind_transfer', 'call.attended_transfer' => ['type' => 'call.transferred', 'call_id' => $call, 'data' => ['call_id' => $call, 'kind' => $e->type === 'call.blind_transfer' ? 'blind' : 'attended', 'to' => (string) ($p['transfer_exten'] ?? '')]],
                'call.parked' => ['type' => 'call.parked', 'call_id' => $call, 'data' => ['call_id' => $call, 'slot' => (string) ($p['parking_space'] ?? '')]],
                'call.dtmf' => ($p['digit'] ?? '') !== '' ? ['type' => 'call.dtmf', 'call_id' => $call, 'data' => ['call_id' => $call, 'leg_id' => $leg, 'digit' => (string) $p['digit']]] : null,
                'call.linked_end' => ['type' => 'call.ended', 'call_id' => $call, 'data' => ['call_id' => $call]],
                default => null,
            };
        }

        return match ($e->type) {
            'voicemail.deposited' => ['type' => 'voicemail.deposited', 'call_id' => null, 'data' => [
                'message_id' => (string) ($p['message_id'] ?? ''),
                'extension_id' => (string) ($p['extension_id'] ?? ''),
                'from' => (string) ($p['caller_id'] ?? ''),
                'seconds' => (int) round(((int) ($p['duration_ms'] ?? 0)) / 1000),
            ]],
            'queue.fact.join' => ['type' => 'queue.caller_joined', 'call_id' => $call, 'data' => ['call_id' => $call, 'queue' => (string) ($p['queue'] ?? ''), 'position' => (int) ($p['position'] ?? 0)]],
            'queue.fact.leave' => ['type' => 'queue.caller_left', 'call_id' => $call, 'data' => ['call_id' => $call, 'queue' => (string) ($p['queue'] ?? '')]],
            'queue.fact.abandon' => ['type' => 'queue.caller_abandoned', 'call_id' => $call, 'data' => ['call_id' => $call, 'queue' => (string) ($p['queue'] ?? ''), 'waited_seconds' => (int) ($p['holdtime'] ?? 0)]],
            'queue.fact.member_pause' => ['type' => 'agent.pause_changed', 'call_id' => null, 'data' => ['queue' => (string) ($p['queue'] ?? ''), 'agent' => self::extension((string) ($p['interface'] ?? '')) ?? (string) ($p['member'] ?? ''), 'reason' => (string) ($p['reason'] ?? '')]],
            'app.captaincode.activated' => ['type' => 'code.activated', 'call_id' => null, 'data' => ['incident_activation' => (string) ($p['uid'] ?? ''), 'code_id' => (string) ($p['code'] ?? ''), 'location' => (string) ($p['loc'] ?? ''), 'extension' => (string) ($p['ext'] ?? '')]],
            'app.captaincode.response' => ['type' => 'code.response', 'call_id' => null, 'data' => ['incident_activation' => (string) ($p['uid'] ?? ''), 'kind' => (string) ($p['kind'] ?? ''), 'who' => (string) ($p['who'] ?? '')]],
            default => null,
        };
    }

    /** "PJSIP/1001@acme.sip-0000002a" or "PJSIP/1001-2@…" → "1001". */
    public static function extension(string $channel): ?string
    {
        return preg_match('#^PJSIP/(\d{2,8})(?:-\d+)?@#', $channel, $m) === 1 ? $m[1] : null;
    }

    private static function direction(string $context): string
    {
        return match (true) {
            str_contains($context, 'from-pstn'), str_contains($context, '-inbound') => 'inbound',
            str_contains($context, 'outbound') => 'outbound',
            default => 'internal',
        };
    }
}
