<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Events;

use CaptainPbx\Modules\CDR\Service\CdrTalkTime;
use CaptainPbx\Modules\CDR\Service\CdrUserfield;
use CaptainPbx\Modules\CDR\Service\CdrQos;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Asterisk\PjsipChannelName;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;

final class CdrConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TrunkDirectory $trunks,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!str_starts_with($event->type, 'call.')) {
            return;
        }
        $type = $event->type;
        $ctx = TenantContext::forTenant($event->tenantId);
        $rawLinked = trim((string) ($event->payload['linkedid'] ?? $event->payload['uniqueid'] ?? ''));
        $this->absorbLinkedids($ctx, $event, $rawLinked);
        $linked = $this->canonicalLinkedid($ctx, $rawLinked);
        $events = $this->factory->tenant('cdr_events', $ctx);
        $celRowId = self::safeCelRowId($event->celRowId);
        $events->insert([
            'type' => $type,
            'source' => $event->source,
            'cel_row_id' => $celRowId,
            'linkedid' => $linked !== '' ? $linked : $rawLinked,
            'payload' => json_encode($event->payload),
            'occurred_at' => $event->ts,
        ]);

        if ($linked === '') {
            return;
        }
        $records = $this->factory->tenant('cdr_records', $ctx);
        $existing = $records->where(['linkedid' => $linked]);
        $cid = (string) ($event->payload['cid_num'] ?? '');
        $exten = (string) ($event->payload['exten'] ?? '');
        // Steps inside a voice agent are not numbers anyone dialed.
        if (preg_match('/^tenant-.+-ai-[0-9a-z]{26}$/', (string) ($event->payload['context'] ?? '')) === 1) {
            $exten = 's';
        }
        $channel = (string) ($event->payload['channel'] ?? '');
        $uid = trim((string) ($event->payload['uniqueid'] ?? ''));
        $stamps = $this->stampsFromPayload($event->payload);
        [$src, $dst] = $this->parties($cid, $exten, $channel, '', '');
        if ($existing === []) {
            $origUid = $uid !== '' ? $uid : $linked;
            $records->insert([
                'uniqueid' => $origUid,
                'linkedid' => $linked,
                'cel_row_id' => $celRowId,
                'source' => $src,
                'destination' => $dst,
                'original_destination' => $dst !== '' ? $dst : null,
                'orig_channel' => $channel !== '' ? substr($channel, 0, 128) : null,
                'start_at' => $event->ts,
                'answer_at' => $event->type === 'call.answered' ? $event->ts : null,
                'end_at' => null,
                'duration' => 0,
                'billsec' => 0,
                'ringsec' => 0,
                'disposition' => $event->type === 'call.answered' ? 'ANSWERED' : 'UNKNOWN',
                'hangup_cause' => null,
                'direction' => $stamps['dir'],
                'did' => $stamps['did'] !== '' ? $stamps['did'] : null,
                'recording_uniqueid' => $stamps['rec'] ? $linked : null,
                'recording_relative' => $stamps['rec']
                    ? CdrUserfield::recordingRelative($linked, $event->ts)
                    : null,
                ...$this->trunkFields($ctx, $channel),
            ]);
            $existing = $records->where(['linkedid' => $linked]);
        }
        if ($existing === []) {
            return;
        }
        $row = $existing[0];
        $alreadyEnded = isset($row['end_at']) && $row['end_at'] !== null && (string) $row['end_at'] !== '';
        $patch = ['cel_row_id' => $celRowId];
        $this->mergeStamps($patch, $row, $stamps, $linked, $event->ts);
        if (($row['start_at'] ?? null) === null || (string) $row['start_at'] === '') {
            $patch['start_at'] = $event->ts;
        }
        $this->patchIdentity($patch, $row, $event, $linked, $uid, $cid, $exten, $channel);
        foreach ($this->trunkFields($ctx, $channel) as $key => $value) {
            if ($value !== null && ((string) ($row[$key] ?? '') === '')) {
                $patch[$key] = $value;
            }
        }
        if ($event->type === 'call.qos') {
            $sample = CdrQos::fromPayload($event->payload);
            if ($sample !== null) {
                foreach (CdrQos::mergeIntoRow($row, $sample) as $key => $value) {
                    $patch[$key] = $value;
                }
            }
        }
        if ($event->type === 'call.answered' || $event->type === 'call.bridged') {
            $patch['answer_at'] = $row['answer_at'] ?? $event->ts;
            $patch['disposition'] = 'ANSWERED';
        }
        $currentDisp = strtoupper((string) ($patch['disposition'] ?? $row['disposition'] ?? ''));
        if ($currentDisp !== 'ANSWERED') {
            if ($type === 'call.busy') {
                $patch['disposition'] = 'BUSY';
            } elseif ($type === 'call.congestion') {
                $patch['disposition'] = 'FAILED';
            }
        }
        $shouldClose = $this->shouldFinalize($event, $row, $uid, $linked);
        if ($shouldClose) {
            $this->applyClose($patch, $row, $event, $ctx, $linked);
        }
        $records->update((string) $row['id'], $patch);
        if ($shouldClose && !$alreadyEnded) {
            $final = $records->find((string) $row['id']);
            if ($final !== null) {
                $this->bumpDaily(
                    $ctx,
                    substr((string) ($final['start_at'] ?? $event->ts), 0, 10),
                    (int) $final['billsec'],
                    (string) $final['disposition'] === 'ANSWERED',
                    CdrUserfield::normalizeDirection((string) ($final['direction'] ?? 'unknown')),
                    1,
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $patch
     * @param array<string, mixed> $row
     */
    private function patchIdentity(
        array &$patch,
        array $row,
        DomainEvent $event,
        string $linked,
        string $uid,
        string $cid,
        string $exten,
        string $channel,
    ): void {
        $origUid = trim((string) ($row['uniqueid'] ?? ''));
        if ($uid !== '' && $uid === $linked && $origUid !== $uid) {
            $patch['uniqueid'] = $uid;
            $origUid = $uid;
        }
        if ((string) ($row['orig_channel'] ?? '') === '' && $channel !== '' && ($origUid === '' || $uid === '' || $uid === $origUid || $uid === $linked)) {
            $patch['orig_channel'] = substr($channel, 0, 128);
        }
        $curSrc = (string) ($row['source'] ?? '');
        $curDst = (string) ($patch['destination'] ?? $row['destination'] ?? '');
        $isOrig = $origUid === '' || $uid === '' || $uid === $origUid || $uid === $linked;
        $srcLocked = $curSrc !== '' && $curSrc !== $curDst;
        [$betterSrc, $betterDst] = $this->parties($cid, $exten, $channel, $curSrc, $curDst);
        if ($betterSrc !== '' && (!$srcLocked || $isOrig)) {
            $patch['source'] = $betterSrc;
        }
        $xfer = trim((string) ($event->payload['transfer_exten'] ?? ''));
        if (
            $xfer !== ''
            && in_array($event->type, ['call.blind_transfer', 'call.attended_transfer', 'call.transfer'], true)
        ) {
            $patch['destination'] = $xfer;
            $curDst = $xfer;
        }
        $retriever = trim((string) ($event->payload['retriever'] ?? $event->payload['peer'] ?? ''));
        $retriever = self::extensionFromChannel($retriever) ?: $retriever;
        if ($event->type === 'call.unparked' && $retriever !== '' && !str_contains($retriever, '/')) {
            $patch['destination'] = $retriever;
            $curDst = $retriever;
        }
        if ($isOrig && $betterDst !== '' && $xfer === '' && $event->type !== 'call.unparked') {
            $origDst = trim((string) ($row['original_destination'] ?? ''));
            if ($origDst === '') {
                $patch['original_destination'] = $betterDst;
            }
            if ($curDst === '' || $curDst === $curSrc) {
                $patch['destination'] = $betterDst;
            }
        } elseif ($curDst === '' && $betterDst !== '') {
            $patch['destination'] = $betterDst;
            if (trim((string) ($row['original_destination'] ?? '')) === '') {
                $patch['original_destination'] = $betterDst;
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function shouldFinalize(DomainEvent $event, array $row, string $uid, string $linked): bool
    {
        $type = $event->type;
        if ($type === 'call.linked_end' || $type === 'call.park_giveup') {
            return true;
        }
        if ($type !== 'call.hangup') {
            return false;
        }
        $orig = trim((string) ($row['uniqueid'] ?? ''));
        if ($orig !== '' && $uid !== '' && $uid === $orig) {
            return true;
        }

        return $orig === '' && ($uid === '' || $uid === $linked);
    }

    /**
     * @param array<string, mixed> $patch
     * @param array<string, mixed> $row
     */
    private function applyClose(
        array &$patch,
        array $row,
        DomainEvent $event,
        TenantContext $ctx,
        string $linked,
    ): void {
        $patch['end_at'] = $event->ts;
        $start = (string) ($patch['start_at'] ?? $row['start_at'] ?? $event->ts);
        $answer = (string) ($patch['answer_at'] ?? $row['answer_at'] ?? '');
        $endTs = strtotime($event->ts);
        $startTs = strtotime($start);
        $patch['duration'] = max(0, $endTs - $startTs);
        $origUid = trim((string) ($patch['uniqueid'] ?? $row['uniqueid'] ?? ''));
        $timeline = $this->timeline($ctx, $linked);
        $patch['billsec'] = $answer !== ''
            ? CdrTalkTime::seconds($timeline, $origUid, $answer, $event->ts)
            : 0;
        $ringEnd = $answer !== '' ? strtotime($answer) : $endTs;
        $patch['ringsec'] = max(0, $ringEnd - $startTs);
        $cause = trim((string) ($event->payload['hangup_cause'] ?? ''));
        if ($cause !== '') {
            $patch['hangup_cause'] = substr($cause, 0, 64);
        }
        if ((string) ($patch['disposition'] ?? $row['disposition'] ?? '') === 'UNKNOWN' || ($row['disposition'] ?? null) === null) {
            $patch['disposition'] = 'NO ANSWER';
        }
    }

    /**
     * @return list<array{type: string, occurred_at: string, uniqueid: string}>
     */
    private function timeline(TenantContext $ctx, string $linked): array
    {
        $rows = $this->factory->tenant('cdr_events', $ctx)->filter(
            [['linkedid', '=', $linked]],
            'occurred_at',
            'ASC',
            2000,
        );
        $out = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            $out[] = [
                'type' => (string) ($row['type'] ?? ''),
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
                'uniqueid' => (string) ($payload['uniqueid'] ?? ''),
            ];
        }

        return $out;
    }

    private function absorbLinkedids(TenantContext $ctx, DomainEvent $event, string $rawLinked): void
    {
        $ids = [];
        foreach ([$rawLinked, (string) ($event->payload['dest_linkedid'] ?? '')] as $id) {
            $id = trim($id);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        $extra = (string) ($event->payload['extra'] ?? '');
        if ($extra !== '' && str_starts_with(trim($extra), '{')) {
            $json = json_decode($extra, true);
            if (is_array($json)) {
                foreach ([
                    'dest_linkedid', 'transferee_channel_linkedid', 'transferer_channel2_linkedid',
                    'transferee_linkedid', 'linkedid2',
                ] as $key) {
                    $v = trim((string) ($json[$key] ?? ''));
                    if ($v !== '') {
                        $ids[$v] = true;
                    }
                }
            }
        }
        $list = array_keys($ids);
        if (count($list) < 2) {
            return;
        }
        $xfer = in_array($event->type, ['call.attended_transfer', 'call.blind_transfer', 'call.transfer'], true);
        $hasDest = trim((string) ($event->payload['dest_linkedid'] ?? '')) !== '';
        if (!$xfer && !$hasDest) {
            return;
        }
        $this->mergeLinkedids($ctx, $list);
    }

    /**
     * @param list<string> $ids
     */
    private function mergeLinkedids(TenantContext $ctx, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
        if (count($ids) < 2) {
            return;
        }
        $records = $this->factory->tenant('cdr_records', $ctx);
        $resolved = [];
        foreach ($ids as $id) {
            $resolved[] = $this->canonicalLinkedid($ctx, $id);
        }
        $resolved = array_values(array_unique($resolved));
        $found = [];
        foreach ($resolved as $id) {
            $row = $records->where(['linkedid' => $id])[0] ?? null;
            if ($row !== null) {
                $found[] = $row;
            }
        }
        $canonical = $resolved[0];
        if ($found !== []) {
            usort($found, static function (array $a, array $b): int {
                return strcmp((string) ($a['start_at'] ?? ''), (string) ($b['start_at'] ?? ''));
            });
            $canonical = (string) $found[0]['linkedid'];
        }
        foreach ($resolved as $id) {
            if ($id !== $canonical) {
                $this->aliasTo($ctx, $id, $canonical);
            }
        }
        foreach ($ids as $id) {
            $c = $this->canonicalLinkedid($ctx, $id);
            if ($c !== $canonical) {
                $this->aliasTo($ctx, $id, $canonical);
            }
        }
    }

    private function aliasTo(TenantContext $ctx, string $alias, string $canonical): void
    {
        if ($alias === '' || $canonical === '' || $alias === $canonical) {
            return;
        }
        $aliases = $this->factory->tenant('cdr_link_aliases', $ctx);
        $existing = $aliases->where(['alias_linkedid' => $alias]);
        if ($existing === []) {
            $aliases->insert([
                'alias_linkedid' => $alias,
                'canonical_linkedid' => $canonical,
            ]);
        } elseif ((string) ($existing[0]['canonical_linkedid'] ?? '') !== $canonical) {
            $aliases->update((string) $existing[0]['id'], ['canonical_linkedid' => $canonical]);
        }
        $events = $this->factory->tenant('cdr_events', $ctx);
        foreach ($events->where(['linkedid' => $alias]) as $event) {
            $events->update((string) $event['id'], ['linkedid' => $canonical]);
        }
        $records = $this->factory->tenant('cdr_records', $ctx);
        $dup = $records->where(['linkedid' => $alias])[0] ?? null;
        if ($dup === null) {
            return;
        }
        $keep = $records->where(['linkedid' => $canonical])[0] ?? null;
        if ($keep === null || (string) $keep['id'] === (string) $dup['id']) {
            if ($keep === null) {
                $records->update((string) $dup['id'], ['linkedid' => $canonical]);
            }

            return;
        }
        $dupEnded = isset($dup['end_at']) && $dup['end_at'] !== null && (string) $dup['end_at'] !== '';
        if ($dupEnded) {
            $this->bumpDaily(
                $ctx,
                substr((string) ($dup['start_at'] ?? ''), 0, 10),
                -1 * (int) ($dup['billsec'] ?? 0),
                (string) ($dup['disposition'] ?? '') === 'ANSWERED',
                CdrUserfield::normalizeDirection((string) ($dup['direction'] ?? 'unknown')),
                -1,
            );
        }
        $records->purgeIds([(string) $dup['id']]);
    }

    private function canonicalLinkedid(TenantContext $ctx, string $linked): string
    {
        $linked = trim($linked);
        if ($linked === '') {
            return '';
        }
        $aliases = $this->factory->tenant('cdr_link_aliases', $ctx);
        $seen = [];
        $cur = $linked;
        for ($i = 0; $i < 8; $i++) {
            if (isset($seen[$cur])) {
                break;
            }
            $seen[$cur] = true;
            $row = $aliases->where(['alias_linkedid' => $cur])[0] ?? null;
            if ($row === null) {
                break;
            }
            $next = trim((string) ($row['canonical_linkedid'] ?? ''));
            if ($next === '' || $next === $cur) {
                break;
            }
            $cur = $next;
        }

        return $cur;
    }

    /**
     * Prefer distinct caller/callee. Callee HANGUP often has cid=exten=the ringing phone.
     *
     * @return array{0: string, 1: string}
     */
    private function parties(string $cid, string $exten, string $channel, string $curSrc, string $curDst): array
    {
        $cid = trim($cid);
        $exten = trim($exten);
        $chanExt = self::extensionFromChannel($channel);
        $src = $curSrc;
        $dst = $curDst;
        if ($cid !== '' && $exten !== '' && $exten !== 's' && $cid !== $exten) {
            return [$cid, $exten];
        }
        if (($src === '' || $src === $dst) && $cid !== '' && $cid !== $dst) {
            $src = $cid;
        }
        if (($src === '' || $src === $dst) && $chanExt !== '' && $chanExt !== $exten && $chanExt !== $dst) {
            $src = $chanExt;
        }
        if (($dst === '' || $dst === $src) && $exten !== '' && $exten !== 's' && $exten !== $src) {
            $dst = $exten;
        }
        if ($src === '' && $cid !== '') {
            $src = $cid;
        }
        if ($dst === '' && $exten !== '' && $exten !== 's') {
            $dst = $exten;
        }

        return [$src, $dst];
    }

    private static function safeCelRowId(?int $id): ?int
    {
        if ($id === null || $id < 1 || $id > 2147483647) {
            return null;
        }

        return $id;
    }

    public static function extensionFromChannel(string $channel): string
    {
        if (preg_match('#^PJSIP/([0-9]+)(?:-|@)#', $channel, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * Match a PJSIP channel to this tenant's trunks only.
     *
     * @return array{trunk_id: ?string, trunk_name: ?string}
     */
    private function trunkFields(TenantContext $ctx, string $channel): array
    {
        $endpoint = PjsipChannelName::endpoint($channel);
        if ($endpoint === null) {
            return ['trunk_id' => null, 'trunk_name' => null];
        }
        foreach ($this->trunks->listForTenant($ctx) as $trunk) {
            if ((string) $trunk['endpoint'] === $endpoint) {
                return [
                    'trunk_id' => (string) $trunk['id'],
                    'trunk_name' => (string) $trunk['name'],
                ];
            }
        }

        return ['trunk_id' => null, 'trunk_name' => null];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{dir: string, did: string, rec: bool}
     */
    private function stampsFromPayload(array $payload): array
    {
        $parsed = CdrUserfield::parse((string) ($payload['userfield'] ?? ''));
        if ($parsed['dir'] === 'unknown' && (string) ($payload['extra'] ?? '') !== '') {
            $extra = CdrUserfield::parse((string) $payload['extra']);
            if ($extra['dir'] !== 'unknown') {
                $parsed['dir'] = $extra['dir'];
            }
            if ($parsed['did'] === '' && $extra['did'] !== '') {
                $parsed['did'] = $extra['did'];
            }
            $parsed['rec'] = $parsed['rec'] || $extra['rec'];
        }
        if ($parsed['dir'] === 'unknown') {
            $parsed['dir'] = CdrUserfield::inferDirectionFromContext((string) ($payload['context'] ?? ''));
        }
        if ($parsed['dir'] === 'inbound' && $parsed['did'] === '') {
            $exten = trim((string) ($payload['exten'] ?? ''));
            if ($exten !== '' && $exten !== 's') {
                $parsed['did'] = $exten;
            }
        }

        return ['dir' => $parsed['dir'], 'did' => $parsed['did'], 'rec' => $parsed['rec']];
    }

    /**
     * @param array<string, mixed> $patch
     * @param array<string, mixed> $row
     * @param array{dir: string, did: string, rec: bool} $stamps
     */
    private function mergeStamps(array &$patch, array $row, array $stamps, string $linked, string $when): void
    {
        $currentDir = CdrUserfield::normalizeDirection((string) ($row['direction'] ?? 'unknown'));
        if ($stamps['dir'] !== 'unknown' && ($currentDir === 'unknown' || $currentDir === '' || $stamps['dir'] !== $currentDir)) {
            if ($currentDir === 'unknown' || $currentDir === 'internal' || $stamps['dir'] !== 'internal') {
                $patch['direction'] = $stamps['dir'];
            }
        } elseif ($currentDir === '' || ($row['direction'] ?? null) === null) {
            $patch['direction'] = 'unknown';
        }
        if ($stamps['did'] !== '' && (string) ($row['did'] ?? '') === '') {
            $patch['did'] = $stamps['did'];
        }
        if ($stamps['rec']) {
            $patch['recording_uniqueid'] = $linked;
            if ((string) ($row['recording_relative'] ?? '') === '') {
                $start = (string) ($row['start_at'] ?? $when);
                $patch['recording_relative'] = CdrUserfield::recordingRelative($linked, $start !== '' ? $start : $when);
            }
        }
    }

    private function bumpDaily(
        TenantContext $ctx,
        string $day,
        int $billsec,
        bool $answered,
        string $direction,
        int $callDelta = 1,
    ): void {
        if ($day === '' || $callDelta === 0) {
            return;
        }
        $table = $this->factory->tenant('cdr_report_daily', $ctx);
        $existing = $table->where(['day' => $day]);
        $calls = $callDelta + (int) ($existing[0]['calls'] ?? 0);
        $ansDelta = $answered ? $callDelta : 0;
        $ans = $ansDelta + (int) ($existing[0]['answered'] ?? 0);
        $dirDelta = $callDelta;
        $inbound = (int) ($existing[0]['inbound'] ?? 0) + ($direction === 'inbound' ? $dirDelta : 0);
        $outbound = (int) ($existing[0]['outbound'] ?? 0) + ($direction === 'outbound' ? $dirDelta : 0);
        $internal = (int) ($existing[0]['internal'] ?? 0) + ($direction === 'internal' ? $dirDelta : 0);
        $missed = (int) ($existing[0]['missed'] ?? 0);
        if ($direction === 'inbound' && !$answered) {
            $missed += $callDelta;
        }
        $payload = [
            'day' => $day,
            'calls' => max(0, $calls),
            'answered' => max(0, $ans),
            'failed' => max(0, max(0, $calls) - max(0, $ans)),
            'talk_seconds' => max(0, $billsec + (int) ($existing[0]['talk_seconds'] ?? 0)),
            'inbound' => max(0, $inbound),
            'outbound' => max(0, $outbound),
            'internal' => max(0, $internal),
            'missed' => max(0, $missed),
        ];
        if ($existing === []) {
            $table->insert($payload);
        } else {
            $table->update((string) $existing[0]['id'], $payload);
        }
    }
}
