<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\CallConnections;

/** Reads the call's own events. Ringing and hold music join nobody, so two joined parties mean an answer. */
final class CdrConnections implements CallConnections
{
    private const STATES = ['call.bridged' => 'answered', 'call.voicemail' => 'voicemail', 'call.linked_end' => 'ended'];

    public function __construct(private readonly RecordsFactory $factory)
    {
    }

    public function connectedAfter(TenantContext $context, array $since): array
    {
        $out = [];
        $events = $this->factory->tenant('cdr_events', $context);
        foreach ($since as $linkedid => $from) {
            $rows = $events->filter([['linkedid', '=', (string) $linkedid], ['type', 'IN', array_keys(self::STATES)], ['occurred_at', '>=', $from]], 'occurred_at', 'ASC', 200);
            foreach ($rows as $r) {
                $state = self::STATES[(string) $r['type']];
                // The first connection counts; the end only when there was none.
                if (!isset($out[$linkedid]) || $out[$linkedid]['state'] === 'ended') {
                    $out[$linkedid] = ['state' => $state, 'at' => substr((string) $r['occurred_at'], 0, 19)];
                }
            }
        }

        return $out;
    }
}
