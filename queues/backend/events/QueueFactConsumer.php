<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Events;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Queue\QueueLiveState;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Writes durable queue facts and folds them into the live snapshot.
 * Hot member-status frames never reach this consumer.
 */
final class QueueFactConsumer implements DomainEventConsumer
{
    /** Live fold ignores events older than this (XAUTOCLAIM of ancient frames). Facts still idempotent. */
    private const LIVE_EVENT_MAX_AGE_SEC = 900;

    /** Ring offers older than this are dropped (caller hung up / agent answered elsewhere). */
    private const OFFER_TTL_SEC = 180;

    /** Absolute max age for an active talk row (ghost Talking after missed AgentComplete). */
    private const ACTIVE_TTL_SEC = 7200;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly QueueLiveState $live,
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!str_starts_with($event->type, 'queue.fact.')) {
            return;
        }
        $ctx = TenantContext::forTenant($event->tenantId);
        $kind = substr($event->type, strlen('queue.fact.'));
        $queueName = $this->str($event->payload, 'queue');
        if ($queueName === '') {
            return;
        }
        $queueId = $this->queueId($ctx, $queueName);
        $key = $this->str($event->payload, 'ami_event_id');
        if ($kind === 'member_add' || $kind === 'member_remove') {
            $this->member($ctx, $event, $kind, $queueId, $queueName, $key);
            return;
        }
        if ($kind === 'member_pause') {
            $this->syncAmiPause($ctx, $event, $queueId);
            return;
        }
        if (in_array($kind, ['ring', 'miss', 'dump'], true)) {
            $this->attempt($ctx, $event, $kind, $queueId, $queueName, $key);
        }
        // AgentCalled/RingNoAnswer fold into live offers so connect can recover the caller.
        if (in_array($kind, ['ring', 'miss'], true)) {
            $this->foldLive($ctx, $event, $kind, $queueId, $queueName);
        }
        $kind = $this->remapAbandonKind($kind, $event);
        if (in_array($kind, ['join', 'leave', 'abandon', 'connect', 'complete', 'dump', 'timeout', 'full', 'empty', 'key'], true)) {
            $this->visit($ctx, $event, $kind, $queueId, $queueName, $key);
            $this->foldLive($ctx, $event, $kind, $queueId, $queueName);
        }
    }

    private function visit(TenantContext $ctx, DomainEvent $event, string $kind, ?string $queueId, string $queueName, string $key): void
    {
        $unique = $this->str($event->payload, 'uniqueid');
        if ($unique === '') {
            return;
        }
        $opKind = '';
        if ($queueId !== null) {
            $snap = $this->live->get($ctx->tenantId(), $queueId);
            $ops = is_array($snap['ops'] ?? null) ? $snap['ops'] : [];
            $op = is_array($ops[$unique] ?? null) ? $ops[$unique] : null;
            if (is_array($op) && (!isset($op['expires_at']) || (int) $op['expires_at'] >= time())) {
                $opKind = strtolower((string) ($op['op'] ?? ''));
            }
        }
        // Supervised reorder leave/rejoin must not flip the visit to abandoned.
        if ($opKind === 'reorder' && ($kind === 'leave' || $kind === 'abandon')) {
            return;
        }
        if ($opKind === 'assign' && ($kind === 'leave' || $kind === 'abandon')) {
            $kind = 'connect';
            if ($this->str($event->payload, 'interface') === '' && $queueId !== null) {
                $snap = $this->live->get($ctx->tenantId(), $queueId);
                $ops = is_array($snap['ops'] ?? null) ? $snap['ops'] : [];
                $op = is_array($ops[$unique] ?? null) ? $ops[$unique] : null;
                $agent = is_array($op) ? (string) ($op['agent_number'] ?? '') : '';
                if ($agent !== '') {
                    $event = new DomainEvent(
                        id: $event->id,
                        type: $event->type,
                        tenantId: $event->tenantId,
                        source: $event->source,
                        celRowId: $event->celRowId,
                        ts: $event->ts,
                        payload: $event->payload + ['interface' => 'Local/' . $agent],
                    );
                }
            }
        }
        $table = $this->factory->tenant('queue_call_facts', $ctx);
        $existing = $table->where(['uniqueid' => $unique, 'queue_name' => $queueName]);
        $when = $this->when($event->ts);
        if ($existing === []) {
            if (!in_array($kind, ['join', 'abandon', 'connect', 'leave', 'timeout'], true)) {
                return;
            }
            $disposition = $this->nextDisposition('waiting', $kind);
            $table->insert([
                'queue_id' => $queueId,
                'queue_name' => $queueName,
                'uniqueid' => mb_substr($unique, 0, 80),
                'linkedid' => $this->nullable($event->payload, 'linkedid', 80),
                'caller' => $this->nullable($event->payload, 'cid_num', 64),
                'agent_interface' => $this->nullable($event->payload, 'interface', 128),
                'disposition' => $disposition,
                'wait_seconds' => $this->int($event->payload, 'holdtime'),
                'talk_seconds' => 0,
                'position' => $this->int($event->payload, 'position'),
                'offered_at' => $when,
                'ended_at' => $kind === 'join' ? null : $when,
                'idempotency_key' => mb_substr($key !== '' ? $key : $unique, 0, 80),
            ]);

            return;
        }
        $row = $existing[0];
        $current = (string) ($row['disposition'] ?? 'waiting');
        // Reorder rejoin: stay waiting, keep offered_at.
        if ($opKind === 'reorder' && $kind === 'join' && $current === 'waiting') {
            return;
        }
        $disposition = $this->nextDisposition($current, $kind);
        $update = ['disposition' => $disposition, 'queue_id' => $queueId];
        $agent = $this->str($event->payload, 'interface');
        if ($agent !== '') {
            $update['agent_interface'] = mb_substr($agent, 0, 128);
        }
        $wait = $this->waitSeconds($event->payload, $row, $when, $kind);
        if ($wait > 0) {
            $update['wait_seconds'] = $wait;
        }
        $talk = $this->int($event->payload, 'talktime');
        if ($talk > 0) {
            $update['talk_seconds'] = $talk;
        }
        if ($kind !== 'join' && $kind !== 'connect') {
            $update['ended_at'] = $when;
        }
        if ($kind === 'connect') {
            $update['ended_at'] = null;
        }
        $table->update((string) $row['id'], $update);
    }

    private function attempt(TenantContext $ctx, DomainEvent $event, string $kind, ?string $queueId, string $queueName, string $key): void
    {
        if ($key === '') {
            return;
        }
        $table = $this->factory->tenant('queue_attempt_facts', $ctx);
        if ($table->where(['idempotency_key' => $key]) !== []) {
            return;
        }
        $table->insert([
            'queue_id' => $queueId,
            'queue_name' => $queueName,
            'uniqueid' => mb_substr($this->str($event->payload, 'uniqueid'), 0, 80),
            'agent_interface' => mb_substr($this->str($event->payload, 'interface'), 0, 128),
            'outcome' => $kind,
            'ring_seconds' => $this->int($event->payload, 'ringtime'),
            'occurred_at' => $this->when($event->ts),
            'idempotency_key' => mb_substr($key, 0, 80),
        ]);
    }

    private function member(TenantContext $ctx, DomainEvent $event, string $kind, ?string $queueId, string $queueName, string $key): void
    {
        if ($key === '') {
            return;
        }
        $table = $this->factory->tenant('queue_member_facts', $ctx);
        if ($table->where(['idempotency_key' => $key]) !== []) {
            return;
        }
        $table->insert([
            'queue_id' => $queueId,
            'queue_name' => $queueName,
            'extension_id' => null,
            'interface' => mb_substr($this->str($event->payload, 'interface'), 0, 128),
            'kind' => $kind === 'member_add' ? 'login' : 'logout',
            'reason' => $this->nullable($event->payload, 'member', 64),
            'occurred_at' => $this->when($event->ts),
            'idempotency_key' => mb_substr($key, 0, 80),
        ]);
    }

    /**
     * Asterisk autopause / QueuePause → MariaDB + qpause device.
     * Ignore AMI echoes older than our last membership write so a late
     * Paused=1 cannot undo *47 / portal Ready.
     */
    private function syncAmiPause(TenantContext $ctx, DomainEvent $event, ?string $queueId): void
    {
        if ($queueId === null) {
            return;
        }
        $iface = $this->str($event->payload, 'interface');
        $number = $this->agentNumberFromInterface($iface);
        if ($number === '') {
            return;
        }
        $extensionId = null;
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number]) as $row) {
            $extensionId = (string) ($row['id'] ?? '');
            break;
        }
        if ($extensionId === null || $extensionId === '') {
            return;
        }
        $pausedRaw = strtolower($this->str($event->payload, 'paused'));
        $paused = in_array($pausedRaw, ['1', 'true', 'yes'], true);
        $reason = $this->nullable($event->payload, 'reason', 64)
            ?? $this->nullable($event->payload, 'paused_reason', 64)
            ?? 'break';
        if ($reason === '') {
            $reason = 'break';
        }
        $eventTs = strtotime((string) $event->ts) ?: 0;
        foreach ($this->factory->tenant('queue_members', $ctx)->where([
            'queue_id' => $queueId,
            'extension_id' => $extensionId,
        ]) as $member) {
            $updatedAt = strtotime((string) ($member['updated_at'] ?? '')) ?: 0;
            // Stale AMI pause/unpause from before our last write (toggle / portal).
            if ($updatedAt > 0 && $eventTs > 0 && $eventTs + 1 < $updatedAt) {
                return;
            }
            $was = (int) ($member['paused'] ?? 0) === 1;
            if ($was !== $paused) {
                $this->factory->tenant('queue_members', $ctx)->update((string) $member['id'], [
                    'paused' => $paused ? 1 : 0,
                    'paused_reason' => $paused ? $reason : null,
                ]);
            }
            $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
            if ($slug !== '') {
                try {
                    $this->ami->setCustomDeviceState(
                        EndpointName::queuePauseDevice($slug, $number),
                        $paused ? 'INUSE' : 'NOT_INUSE',
                    );
                } catch (\Throwable) {
                    // Best-effort mirror for queue-agent dialplan.
                }
            }

            return;
        }
    }

    private function foldLive(TenantContext $ctx, DomainEvent $event, string $kind, ?string $queueId, string $queueName): void
    {
        if ($queueId === null) {
            return;
        }
        $snap = $this->live->get($ctx->tenantId(), $queueId) ?? [
            'waiting' => 0,
            'talking' => 0,
            'offered_today' => 0,
            'answered_today' => 0,
            'abandoned_today' => 0,
            'callers' => [],
            'active' => [],
            'known_callers' => [],
            'offers' => [],
        ];
        $waiting = (int) ($snap['waiting'] ?? 0);
        $talking = (int) ($snap['talking'] ?? 0);
        $callers = is_array($snap['callers'] ?? null) ? $snap['callers'] : [];
        $active = is_array($snap['active'] ?? null) ? $snap['active'] : [];
        $known = is_array($snap['known_callers'] ?? null) ? $snap['known_callers'] : [];
        $offers = is_array($snap['offers'] ?? null) ? $snap['offers'] : [];
        $ops = is_array($snap['ops'] ?? null) ? $snap['ops'] : [];
        // Callers that left without a reason yet: Asterisk sends the Leave first and the
        // timeout / abandon reason after it, so that later reason still counts once.
        $left = [];
        foreach (is_array($snap['left'] ?? null) ? $snap['left'] : [] as $uid => $at) {
            if (is_string($uid) && (int) $at >= time() - self::OFFER_TTL_SEC) {
                $left[$uid] = (int) $at;
            }
        }
        [$active, $ops] = $this->pruneExpiredOps($active, $ops);
        $active = $this->pruneStaleActive($active);
        $offers = $this->pruneStaleOffers($offers);
        $eventTs = strtotime((string) $event->ts) ?: 0;
        $unique = $this->str($event->payload, 'uniqueid');
        $linked = $this->str($event->payload, 'linkedid');
        $destUnique = $this->str($event->payload, 'dest_uniqueid');
        $cid = $this->str($event->payload, 'cid_num');
        $channel = $this->str($event->payload, 'channel');
        $ifaceEarly = $this->str($event->payload, 'interface');
        $agentEarly = $this->agentNumberFromInterface($ifaceEarly);
        // Never stash agent-extension / unknown placeholders into known_callers.
        if ($unique !== '' && !$this->isPlaceholderCaller($cid, $agentEarly)) {
            $known[$unique] = $cid;
        }
        if ($linked !== '' && !$this->isPlaceholderCaller($cid, $agentEarly)) {
            $known[$linked] = $cid;
        }
        $op = null;
        foreach ($ops as $key => $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            if ($key === $unique || strcasecmp((string) $key, $unique) === 0
                || ($linked !== '' && ($key === $linked || strcasecmp((string) $key, $linked) === 0))) {
                $op = $candidate;
                if ($key !== $unique && $unique !== '') {
                    unset($ops[$key]);
                    $ops[$unique] = $candidate;
                }
                break;
            }
        }
        $opKind = is_array($op) ? strtolower((string) ($op['op'] ?? '')) : '';
        if (is_array($op) && isset($op['expires_at']) && (int) $op['expires_at'] < time()) {
            unset($ops[$unique]);
            $op = null;
            $opKind = '';
        }
        $stillWaiting = $this->hasCaller($callers, $unique)
            || ($linked !== '' && $this->hasCaller($callers, $linked))
            || ($destUnique !== '' && $this->hasCaller($callers, $destUnique));
        // Stale XAUTOCLAIM frames: still fold join/leave/connect (board must match Asterisk).
        // Only ignore ancient ring/miss/complete mutations that would clobber a fresher talk state.
        $eventAge = $eventTs > 0 ? (time() - $eventTs) : 0;
        $staleNoise = $eventAge > self::LIVE_EVENT_MAX_AGE_SEC
            && in_array($kind, ['ring', 'miss', 'complete'], true);
        if ($staleNoise) {
            // Keep pruned snap; skip noisy mutations only.
        } elseif ($kind === 'ring') {
            $iface = $ifaceEarly;
            $agentNum = $agentEarly;
            $caller = $this->usableCaller($cid, $agentNum);
            $waitingRow = $this->findCaller($callers, $unique);
            if ($waitingRow === null && $linked !== '') {
                $waitingRow = $this->findCaller($callers, $linked);
            }
            if ($caller === '' && is_array($waitingRow)) {
                $caller = $this->usableCaller((string) ($waitingRow['caller'] ?? ''), $agentNum);
            }
            if ($caller === '' && $unique !== '') {
                $caller = $this->usableCaller(is_string($known[$unique] ?? null) ? (string) $known[$unique] : '', $agentNum);
            }
            if ($caller === '' && $linked !== '') {
                $caller = $this->usableCaller(is_string($known[$linked] ?? null) ? (string) $known[$linked] : '', $agentNum);
            }
            if ($caller !== '') {
                if ($unique !== '') {
                    $known[$unique] = $caller;
                }
                if ($linked !== '') {
                    $known[$linked] = $caller;
                }
            }
            if ($agentNum !== '') {
                $offers[$agentNum] = [
                    'caller' => $caller,
                    'caller_name' => is_array($waitingRow) ? (string) ($waitingRow['caller_name'] ?? '') : '',
                    'uniqueid' => $unique,
                    'linkedid' => $linked !== '' ? $linked : $unique,
                    'interface' => $iface,
                    'at' => $this->when($event->ts),
                ];
            }
        } elseif ($kind === 'miss') {
            $agentNum = $agentEarly;
            if ($agentNum !== '' && is_array($offers[$agentNum] ?? null)) {
                $offerUnique = (string) ($offers[$agentNum]['uniqueid'] ?? '');
                $offerLinked = (string) ($offers[$agentNum]['linkedid'] ?? '');
                if ($offerUnique === ''
                    || $offerUnique === $unique
                    || ($linked !== '' && ($offerUnique === $linked || $offerLinked === $linked))) {
                    unset($offers[$agentNum]);
                }
            }
        } elseif ($kind === 'join') {
            $preserveJoined = is_array($op) ? (string) ($op['joined_at'] ?? '') : '';
            $priority = is_array($op) && isset($op['priority']) ? (int) $op['priority'] : 0;
            if ($opKind !== 'reorder') {
                ++$waiting;
                $snap['offered_today'] = (int) ($snap['offered_today'] ?? 0) + 1;
            } else {
                ++$waiting;
            }
            if ($cid === '' && is_array($op)) {
                $cid = (string) ($op['caller'] ?? '');
            }
            $cidName = $this->str($event->payload, 'cid_name');
            if ($this->isPlaceholderCaller($cid) && $cidName !== '' && !$this->isPlaceholderCaller($cidName)) {
                $cid = $cidName;
            }
            if ($channel === '' && is_array($op)) {
                $channel = (string) ($op['channel'] ?? '');
            }
            $callers = $this->dropCaller($callers, $unique);
            if ($linked !== '' && $linked !== $unique) {
                $callers = $this->dropCaller($callers, $linked);
            }
            $callers[] = [
                'uniqueid' => $unique,
                'linkedid' => $linked !== '' ? $linked : $unique,
                'caller' => $cid,
                'caller_name' => $cidName,
                'channel' => $channel,
                'priority' => $priority,
                'position' => $this->int($event->payload, 'position'),
                'joined_at' => $preserveJoined !== '' ? $preserveJoined : $this->when($event->ts),
            ];
            if (!$this->isPlaceholderCaller($cid)) {
                $known[$unique] = $cid;
                if ($linked !== '') {
                    $known[$linked] = $cid;
                }
            }
            if ($opKind === 'reorder') {
                unset($ops[$unique]);
            }
        } elseif ($kind === 'connect') {
            unset($left[$unique], $left[$linked], $left[$destUnique]);
            $waitingRow = $this->findCaller($callers, $unique);
            if ($waitingRow === null && $linked !== '') {
                $waitingRow = $this->findCaller($callers, $linked);
            }
            if ($waitingRow === null && $destUnique !== '') {
                $waitingRow = $this->findCaller($callers, $destUnique);
            }
            $iface = $ifaceEarly;
            $agentNum = $agentEarly;
            $offer = $agentNum !== '' && is_array($offers[$agentNum] ?? null) ? $offers[$agentNum] : null;
            // Match waiting via ring-offer uniqueids when AgentConnect Uniqueid is the member leg.
            if ($waitingRow === null && is_array($offer)) {
                $offerUnique = (string) ($offer['uniqueid'] ?? '');
                $offerLinked = (string) ($offer['linkedid'] ?? '');
                if ($offerUnique !== '') {
                    $waitingRow = $this->findCaller($callers, $offerUnique);
                }
                if ($waitingRow === null && $offerLinked !== '') {
                    $waitingRow = $this->findCaller($callers, $offerLinked);
                }
            }
            // Do NOT fall back to "sole waiter": Leave often runs before Connect and leaves
            // one unrelated caller in the list - that used to steal them off the board while
            // Asterisk still had them waiting.
            $callerUnique = is_array($waitingRow)
                ? (string) ($waitingRow['uniqueid'] ?? $unique)
                : $unique;
            // Assign Leave already moved this call into active[] - coalesce, do not double-count.
            $priorActive = $this->findActiveLoose(
                $active,
                [$unique, $linked, $destUnique, $callerUnique],
                $agentNum,
            );
            // Stale AgentConnect reclaim must not overwrite a newer talk leg for this agent.
            $staleConnect = false;
            if (is_array($priorActive) && $eventTs > 0) {
                $priorConnected = strtotime((string) ($priorActive['connected_at'] ?? '')) ?: 0;
                $priorIds = [
                    (string) ($priorActive['uniqueid'] ?? ''),
                    (string) ($priorActive['caller_uniqueid'] ?? ''),
                    (string) ($priorActive['linkedid'] ?? ''),
                ];
                $sameCall = ($unique !== '' && in_array($unique, $priorIds, true))
                    || ($linked !== '' && in_array($linked, $priorIds, true))
                    || ($callerUnique !== '' && in_array($callerUnique, $priorIds, true));
                if (!$sameCall && $priorConnected > 0 && $eventTs + 1 < $priorConnected) {
                    $staleConnect = true;
                }
            }
            if (!$staleConnect) {
            $alreadyCounted = $priorActive !== null;
            if ($waitingRow !== null) {
                $waiting = max(0, $waiting - 1);
                $callers = $this->dropCaller($callers, $callerUnique);
            } elseif ($stillWaiting) {
                $waiting = max(0, $waiting - 1);
                $callers = $this->dropCaller($callers, $unique);
                if ($linked !== '') {
                    $callers = $this->dropCaller($callers, $linked);
                }
            }
            if (!$alreadyCounted) {
                ++$talking;
                $snap['answered_today'] = (int) ($snap['answered_today'] ?? 0) + 1;
            }
            $caller = $this->usableCaller($cid, $agentNum);
            $callerName = $this->str($event->payload, 'cid_name');
            if ($caller === '' && is_array($waitingRow)) {
                $caller = $this->usableCaller((string) ($waitingRow['caller'] ?? ''), $agentNum);
            }
            if ($callerName === '' && is_array($waitingRow)) {
                $callerName = (string) ($waitingRow['caller_name'] ?? '');
            }
            if ($caller === '' && is_array($priorActive)) {
                $caller = $this->usableCaller((string) ($priorActive['caller'] ?? ''), $agentNum);
            }
            if ($callerName === '' && is_array($priorActive)) {
                $callerName = (string) ($priorActive['caller_name'] ?? '');
            }
            if ($caller === '' && $callerUnique !== '') {
                $caller = $this->usableCaller(is_string($known[$callerUnique] ?? null) ? (string) $known[$callerUnique] : '', $agentNum);
            }
            if ($caller === '' && $unique !== '') {
                $caller = $this->usableCaller(is_string($known[$unique] ?? null) ? (string) $known[$unique] : '', $agentNum);
            }
            if ($caller === '' && $linked !== '') {
                $caller = $this->usableCaller(is_string($known[$linked] ?? null) ? (string) $known[$linked] : '', $agentNum);
            }
            if ($caller === '' && is_array($offer)) {
                $caller = $this->usableCaller((string) ($offer['caller'] ?? ''), $agentNum);
            }
            if ($callerName === '' && is_array($offer)) {
                $callerName = (string) ($offer['caller_name'] ?? '');
            }
            // Leave often emptied waiting[] before Connect - last resort: sole remaining waiter
            // only when this connect still has no CID (do not steal multi-wait queues).
            if ($caller === '' && count($callers) === 1 && is_array($callers[0] ?? null)) {
                $caller = $this->usableCaller((string) ($callers[0]['caller'] ?? ''), $agentNum);
                if ($callerName === '') {
                    $callerName = (string) ($callers[0]['caller_name'] ?? '');
                }
            }
            if ($caller !== '') {
                if ($unique !== '') {
                    $known[$unique] = $caller;
                }
                if ($callerUnique !== '' && $callerUnique !== $unique) {
                    $known[$callerUnique] = $caller;
                }
                if ($linked !== '') {
                    $known[$linked] = $caller;
                }
            }
            // Replace any assign-stub / prior row for this call or agent.
            $active = $this->dropActiveLoose(
                $active,
                [$unique, $linked, $destUnique, $callerUnique],
                $agentNum,
            );
            $active[] = [
                'uniqueid' => $unique,
                'caller_uniqueid' => $callerUnique !== $unique ? $callerUnique : (string) ($priorActive['caller_uniqueid'] ?? $callerUnique),
                'linkedid' => $linked,
                'caller' => $caller,
                'caller_name' => $callerName,
                'agent_interface' => $iface,
                'agent_number' => $agentNum,
                'connected_at' => $this->when($event->ts),
            ];
            unset($ops[$unique], $ops[$callerUnique]);
            if ($linked !== '') {
                unset($ops[$linked]);
            }
            // ringall: clear every agent's offer for this call, not only the one who answered.
            $offers = $this->dropOffersForCall($offers, $unique, $linked, $callerUnique);
            }
        } elseif ($kind === 'complete') {
            // Match by call ids only - never by agent alone (stale Complete would clear a new talk).
            $activeRow = $this->findActiveLoose(
                $active,
                [$unique, $linked, $destUnique],
                '',
            );
            // Ids often disagree (member leg vs caller leg). Clear this agent's row only when
            // Complete is at/after that row's connect time - never a Completethat predates a newer talk.
            if ($activeRow === null && $agentEarly !== '') {
                $byAgent = $this->findActiveLoose($active, [], $agentEarly);
                if (is_array($byAgent)) {
                    $connected = strtotime((string) ($byAgent['connected_at'] ?? '')) ?: 0;
                    if ($eventTs <= 0 || $connected <= 0 || $eventTs + 1 >= $connected) {
                        $activeRow = $byAgent;
                    }
                }
            }
            $callerUnique = is_array($activeRow) ? (string) ($activeRow['caller_uniqueid'] ?? '') : '';
            $dropIds = [$unique, $linked, $destUnique, $callerUnique];
            if (is_array($activeRow)) {
                $dropIds[] = (string) ($activeRow['uniqueid'] ?? '');
                $dropIds[] = (string) ($activeRow['linkedid'] ?? '');
            }
            $active = $this->dropActiveLoose(
                $active,
                $dropIds,
                is_array($activeRow) ? (string) ($activeRow['agent_number'] ?? '') : '',
            );
            unset($known[$unique], $ops[$unique]);
            if ($callerUnique !== '') {
                unset($known[$callerUnique], $ops[$callerUnique]);
            }
            if ($linked !== '') {
                unset($known[$linked], $ops[$linked]);
            }
            $offers = $this->dropOffersForCall($offers, $unique, $linked, $callerUnique);
        } elseif (in_array($kind, ['abandon', 'leave', 'dump', 'timeout', 'full', 'empty', 'key'], true)) {
            if ($opKind === 'reorder' && $kind === 'leave') {
                // Redirect-fallback reorder: keep the waiting row until rejoin. Dropping here
                // briefly (or permanently if rejoin fails) emptied the board while Asterisk
                // still held the caller.
                // Keep ops until rejoin; do not abandon.
            } elseif ($opKind === 'assign' && ($kind === 'leave' || $kind === 'abandon')) {
                if ($stillWaiting) {
                    $waiting = max(0, $waiting - 1);
                    $callers = $this->dropCaller($callers, $unique);
                    if ($linked !== '') {
                        $callers = $this->dropCaller($callers, $linked);
                    }
                }
                ++$talking;
                $snap['answered_today'] = (int) ($snap['answered_today'] ?? 0) + 1;
                $agentNum = (string) ($op['agent_number'] ?? '');
                $caller = $cid !== '' ? $this->usableCaller($cid, $agentNum) : '';
                if ($caller === '' && is_array($op)) {
                    $caller = $this->usableCaller((string) ($op['caller'] ?? ''), $agentNum);
                }
                if ($caller === '' && $unique !== '') {
                    $caller = $this->usableCaller(is_string($known[$unique] ?? null) ? (string) $known[$unique] : '', $agentNum);
                }
                $active = $this->dropActiveLoose($active, [$unique, $linked], $agentNum);
                $active[] = [
                    'uniqueid' => $unique,
                    'caller_uniqueid' => $unique,
                    'linkedid' => $linked,
                    'caller' => $caller,
                    'agent_interface' => $agentNum !== '' ? 'Local/' . $agentNum : '',
                    'agent_number' => $agentNum,
                    'connected_at' => $this->when($event->ts),
                ];
                if ($agentNum !== '') {
                    unset($offers[$agentNum]);
                }
                // Keep ops until complete so visit() can mark answered.
            } elseif ($stillWaiting) {
                $waiting = max(0, $waiting - 1);
                $callers = $this->dropCaller($callers, $unique);
                if ($linked !== '') {
                    $callers = $this->dropCaller($callers, $linked);
                }
                // Asterisk emits QueueCallerLeave immediately before AgentConnect on answer.
                // That Leave must not count as abandon or wipe known_callers (CID recovery).
                if (in_array($kind, ['abandon', 'dump', 'timeout'], true)) {
                    $snap['abandoned_today'] = (int) ($snap['abandoned_today'] ?? 0) + 1;
                } elseif ($kind === 'leave') {
                    // Wall-clock time: replayed frames can be older than the window themselves.
                    $at = time();
                    $left[$unique] = $at;
                    if ($linked !== '') {
                        $left[$linked] = $at;
                    }
                }
                if (in_array($kind, ['abandon', 'dump', 'timeout', 'full', 'empty', 'key'], true)) {
                    unset($known[$unique], $ops[$unique]);
                    if ($linked !== '') {
                        unset($known[$linked], $ops[$linked]);
                    }
                    $offers = $this->dropOffersForCall($offers, $unique, $linked, '');
                }
            } elseif (in_array($kind, ['abandon', 'dump', 'timeout'], true)
                && (isset($left[$unique]) || ($linked !== '' && isset($left[$linked])))) {
                $snap['abandoned_today'] = (int) ($snap['abandoned_today'] ?? 0) + 1;
                unset($left[$unique], $left[$linked], $known[$unique], $ops[$unique]);
                if ($linked !== '') {
                    unset($known[$linked], $ops[$linked]);
                }
                $offers = $this->dropOffersForCall($offers, $unique, $linked, '');
            }
        }
        $snap['waiting'] = count($callers);
        $snap['talking'] = count($active);
        $snap['callers'] = $this->renumberWaitingCallers(array_values($callers));
        $snap['active'] = array_values($active);
        $snap['known_callers'] = $this->pruneKnownCallers($known, $callers, $active);
        // Empty PHP arrays encode as JSON [] - portal treats offers as a map.
        $snap['offers'] = $offers === [] ? new \stdClass() : $offers;
        $snap['ops'] = $ops;
        $snap['left'] = $left === [] ? new \stdClass() : $left;
        $snap['queue_name'] = $queueName;
        $snap['seq'] = (int) ($snap['seq'] ?? 0) + 1;
        $snap['updated_at'] = $this->when($event->ts);
        $this->live->put($ctx->tenantId(), $queueId, $snap);
    }

    /**
     * Drop expired supervisor ops and any assign stubs that never completed.
     *
     * @param list<mixed> $active
     * @param array<string, mixed> $ops
     * @return array{0: list<mixed>, 1: array<string, mixed>}
     */
    private function pruneExpiredOps(array $active, array $ops): array
    {
        $now = time();
        foreach ($ops as $uid => $op) {
            if (!is_array($op)) {
                unset($ops[$uid]);
                continue;
            }
            $expires = (int) ($op['expires_at'] ?? 0);
            if ($expires <= 0 || $expires >= $now) {
                continue;
            }
            if ((string) ($op['op'] ?? '') === 'assign') {
                $agent = (string) ($op['agent_number'] ?? '');
                $active = $this->dropActiveLoose($active, [(string) $uid], $agent);
            }
            unset($ops[$uid]);
        }

        return [$active, $ops];
    }

    /**
     * Ghost "Talking" rows after a missed AgentComplete - drop by absolute age.
     *
     * @param list<mixed> $active
     * @return list<mixed>
     */
    private function pruneStaleActive(array $active): array
    {
        $now = time();
        $keep = [];
        foreach ($active as $row) {
            if (!is_array($row)) {
                continue;
            }
            $at = strtotime((string) ($row['connected_at'] ?? '')) ?: 0;
            if ($at > 0 && ($now - $at) > self::ACTIVE_TTL_SEC) {
                continue;
            }
            $keep[] = $row;
        }

        return $keep;
    }

    /**
     * @param array<string, mixed> $offers
     * @return array<string, mixed>
     */
    private function pruneStaleOffers(array $offers): array
    {
        $now = time();
        foreach ($offers as $agent => $row) {
            if (!is_array($row)) {
                unset($offers[$agent]);
                continue;
            }
            $at = strtotime((string) ($row['at'] ?? '')) ?: 0;
            if ($at > 0 && ($now - $at) > self::OFFER_TTL_SEC) {
                unset($offers[$agent]);
            }
        }

        return $offers;
    }

    /**
     * @param array<string, mixed> $known
     * @param list<mixed> $callers
     * @param list<mixed> $active
     * @return array<string, mixed>
     */
    private function pruneKnownCallers(array $known, array $callers, array $active): array
    {
        if (count($known) <= 200) {
            return $known;
        }
        $keep = [];
        foreach ($callers as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['uniqueid', 'linkedid'] as $field) {
                $id = (string) ($row[$field] ?? '');
                if ($id !== '' && isset($known[$id])) {
                    $keep[$id] = $known[$id];
                }
            }
        }
        foreach ($active as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['uniqueid', 'caller_uniqueid', 'linkedid'] as $field) {
                $id = (string) ($row[$field] ?? '');
                if ($id !== '' && isset($known[$id])) {
                    $keep[$id] = $known[$id];
                }
            }
        }

        return $keep !== [] ? $keep : array_slice($known, -100, null, true);
    }

    /** @param list<mixed> $callers @return list<mixed> */
    private function dropCaller(array $callers, string $unique): array
    {
        return array_values(array_filter(
            $callers,
            static fn (mixed $row): bool => !is_array($row) || (string) ($row['uniqueid'] ?? '') !== $unique,
        ));
    }

    /**
     * Keep board positions 1..N in offer order (priority desc, then join time).
     * AMI Position alone can duplicate after priority changes.
     *
     * @param list<mixed> $callers
     * @return list<array<string, mixed>>
     */
    private function renumberWaitingCallers(array $callers): array
    {
        $rows = [];
        foreach ($callers as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        usort($rows, static function (array $a, array $b): int {
            $pr = (int) ($b['priority'] ?? 0) <=> (int) ($a['priority'] ?? 0);
            if ($pr !== 0) {
                return $pr;
            }
            $ta = (string) ($a['joined_at'] ?? '');
            $tb = (string) ($b['joined_at'] ?? '');
            if ($ta !== '' && $tb !== '' && $ta !== $tb) {
                return $ta <=> $tb;
            }

            return strcmp((string) ($a['uniqueid'] ?? ''), (string) ($b['uniqueid'] ?? ''));
        });
        $n = 1;
        foreach ($rows as &$row) {
            $row['position'] = $n;
            ++$n;
        }
        unset($row);

        return $rows;
    }

    /** @param list<mixed> $active @return list<mixed> */
    private function dropActive(array $active, string $unique): array
    {
        return $this->dropActiveLoose($active, [$unique], '');
    }

    /**
     * @param list<mixed> $active
     * @param list<string> $ids
     * @return list<mixed>
     */
    private function dropActiveLoose(array $active, array $ids, string $agentNumber): array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== ''));
        $agentNumber = trim($agentNumber);

        return array_values(array_filter(
            $active,
            function (mixed $row) use ($ids, $agentNumber): bool {
                if (!is_array($row)) {
                    return false;
                }
                foreach ($ids as $id) {
                    if ((string) ($row['uniqueid'] ?? '') === $id
                        || (string) ($row['caller_uniqueid'] ?? '') === $id
                        || (string) ($row['linkedid'] ?? '') === $id) {
                        return false;
                    }
                }
                // Agent-only drop is for connect coalesce - never used alone on Complete.
                if ($agentNumber !== '' && $ids === [] && (string) ($row['agent_number'] ?? '') === $agentNumber) {
                    return false;
                }
                if ($agentNumber !== '' && $ids !== [] && (string) ($row['agent_number'] ?? '') === $agentNumber) {
                    return false;
                }

                return true;
            },
        ));
    }

    /** @param list<mixed> $callers */
    private function hasCaller(array $callers, string $unique): bool
    {
        return $this->findCaller($callers, $unique) !== null;
    }

    /** @param list<mixed> $active */
    private function hasActive(array $active, string $unique): bool
    {
        return $this->findActive($active, $unique) !== null;
    }

    /** @param list<mixed> $callers @return array<string, mixed>|null */
    private function findCaller(array $callers, string $unique): ?array
    {
        if ($unique === '') {
            return null;
        }
        foreach ($callers as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((string) ($row['uniqueid'] ?? '') === $unique) {
                return $row;
            }
            if ((string) ($row['linkedid'] ?? '') === $unique) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Drop ring offers for every agent that was offered this call (ringall siblings).
     *
     * @param array<string, mixed> $offers
     * @return array<string, mixed>
     */
    private function dropOffersForCall(array $offers, string $unique, string $linked, string $callerUnique): array
    {
        foreach ($offers as $offerAgent => $offerRow) {
            if (!is_array($offerRow)) {
                continue;
            }
            $ou = (string) ($offerRow['uniqueid'] ?? '');
            $ol = (string) ($offerRow['linkedid'] ?? '');
            if ($ou === '' && $ol === '') {
                continue;
            }
            if (($unique !== '' && ($ou === $unique || $ol === $unique))
                || ($linked !== '' && ($ou === $linked || $ol === $linked))
                || ($callerUnique !== '' && ($ou === $callerUnique || $ol === $callerUnique))) {
                unset($offers[$offerAgent]);
            }
        }

        return $offers;
    }

    /** @param list<mixed> $active @return array<string, mixed>|null */
    private function findActive(array $active, string $unique): ?array
    {
        return $this->findActiveLoose($active, [$unique], '');
    }

    /**
     * @param list<mixed> $active
     * @param list<string> $ids
     * @return array<string, mixed>|null
     */
    private function findActiveLoose(array $active, array $ids, string $agentNumber): ?array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== ''));
        $agentNumber = trim($agentNumber);
        // Call ids first - never prefer agent-only when ids are present (stale Complete).
        foreach ($active as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($ids as $id) {
                if ((string) ($row['uniqueid'] ?? '') === $id
                    || (string) ($row['caller_uniqueid'] ?? '') === $id
                    || (string) ($row['linkedid'] ?? '') === $id) {
                    return $row;
                }
            }
        }
        if ($agentNumber === '') {
            return null;
        }
        foreach ($active as $row) {
            if (is_array($row) && (string) ($row['agent_number'] ?? '') === $agentNumber) {
                return $row;
            }
        }

        return null;
    }

    private function agentNumberFromInterface(string $iface): string
    {
        $iface = trim($iface);
        if ($iface === '') {
            return '';
        }
        // Local/1001@tenant-queue-agent/n  (and DestChannel …;1 variants)
        if (preg_match('#^Local/([0-9]{2,8})@#i', $iface, $m) === 1) {
            return $m[1];
        }
        if (preg_match('#^PJSIP/([0-9]{2,8})(?:[-@/;]|$)#i', $iface, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    private function isPlaceholderCaller(string $cid, string $agentNum = ''): bool
    {
        $cid = trim($cid);
        if ($cid === '') {
            return true;
        }
        $lower = strtolower($cid);
        if (in_array($lower, ['unknown', '<unknown>', 'anonymous', '<anonymous>'], true)) {
            return true;
        }

        return $agentNum !== '' && $cid === $agentNum;
    }

    private function usableCaller(string $cid, string $agentNum = ''): string
    {
        $cid = trim($cid);

        return $this->isPlaceholderCaller($cid, $agentNum) ? '' : $cid;
    }

    private function remapAbandonKind(string $kind, DomainEvent $event): string
    {
        if ($kind !== 'abandon') {
            return $kind;
        }
        $reason = strtolower($this->str($event->payload, 'reason'));

        return match ($reason) {
            'timeout', 'exitwithtimeout' => 'timeout',
            'exitwithkey' => 'key',
            'full' => 'full',
            'joinempty', 'leaveempty', 'joinunavail', 'leaveunavail' => 'empty',
            default => 'abandon',
        };
    }

    private function nextDisposition(string $current, string $kind): string
    {
        $incoming = match ($kind) {
            'join' => 'waiting',
            'leave', 'abandon' => 'abandoned',
            'connect' => 'answered',
            'complete' => 'complete',
            'dump' => 'dumped',
            'timeout' => 'timeout',
            'full' => 'full',
            'empty' => 'empty',
            'key' => 'key',
            default => $kind,
        };
        if ($current === '' || $current === 'waiting' || $current === 'left') {
            return $incoming;
        }
        if (in_array($current, ['answered', 'complete'], true)) {
            return $kind === 'complete' ? 'complete' : $current;
        }
        if ($kind === 'connect') {
            return 'answered';
        }
        if ($kind === 'complete') {
            return 'complete';
        }
        if (in_array($kind, ['timeout', 'full', 'empty', 'key'], true)) {
            return $incoming;
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $row
     */
    private function waitSeconds(array $payload, array $row, string $when, string $kind): int
    {
        $wait = $this->int($payload, 'holdtime');
        if ($wait > 0) {
            return $wait;
        }
        if ($kind === 'join') {
            return 0;
        }
        $offered = strtotime((string) ($row['offered_at'] ?? '')) ?: 0;
        $ended = strtotime($when) ?: 0;
        if ($offered > 0 && $ended >= $offered) {
            return $ended - $offered;
        }

        return (int) ($row['wait_seconds'] ?? 0);
    }

    private function queueId(TenantContext $ctx, string $queueName): ?string
    {
        if (preg_match('/-(\d{2,8})$/', $queueName, $m) !== 1) {
            return null;
        }
        $rows = $this->factory->tenant('queues', $ctx)->where(['number' => $m[1]]);

        return isset($rows[0]['id']) ? (string) $rows[0]['id'] : null;
    }

    /** @param array<string, mixed> $payload */
    private function str(array $payload, string $key): string
    {
        $value = $payload[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string, mixed> $payload */
    private function int(array $payload, string $key): int
    {
        $value = $this->str($payload, $key);

        return ctype_digit($value) ? (int) $value : 0;
    }

    /** @param array<string, mixed> $payload */
    private function nullable(array $payload, string $key, int $len): ?string
    {
        $value = $this->str($payload, $key);

        return $value === '' ? null : mb_substr($value, 0, $len);
    }

    private function when(string $ts): string
    {
        $ts = trim($ts);
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $ts, $m) === 1) {
            return str_replace('T', ' ', substr($m[0], 0, 19));
        }

        return gmdate('Y-m-d H:i:s');
    }
}
