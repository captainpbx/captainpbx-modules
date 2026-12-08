<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Engine\Config\OutreachDialplanProvider;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\AttemptResult;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\CallRequest;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\GuardVerdict;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachResultSink;
use DateTimeImmutable;

final class OutreachEngine implements OutreachDispatcher
{
    private const TABLE = 'outreach_attempts';

    /** How long after dialing an attempt may stay open before it is treated as lost. */
    private const LEASE_SECONDS = 1200;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
        private readonly CallingGuard $guard,
        private readonly OutreachResultSink $sink,
        private readonly NotificationCenter $notifications,
        private readonly Clock $clock,
    ) {
    }

    public function check(CallRequest $request): GuardVerdict
    {
        return $this->guard->check($request, $this->clock->now());
    }

    public function submit(CallRequest $request): string
    {
        $verdict = $this->check($request);
        if (!$verdict->allowed) {
            throw new OutreachRefused($verdict->reason, $verdict->retryAt);
        }
        $ctx = TenantContext::forTenant($request->tenantId);
        $slug = $this->tenants->slug($request->tenantId) ?? '';
        if ($slug === '') {
            throw new OutreachRefused('tenant');
        }
        $number = CallingGuard::normalizeNumber($request->number);
        $now = $this->now();
        $notBefore = $request->notBefore !== null && $request->notBefore > $now ? $request->notBefore : $now;

        return $this->factory->tenant(self::TABLE, $ctx)->insert([
            'request_tag' => substr($request->tag, 0, 64),
            'number' => $number,
            'dial_kind' => $request->dialKind === 'extension' ? 'extension' : 'pstn',
            'caller_id' => $request->callerId,
            'state' => 'queued',
            'not_before' => $notBefore,
            'seconds' => 0,
            'is_test' => $request->isTest ? 1 : 0,
            'payload' => json_encode($this->payload($request, $slug, $number), JSON_THROW_ON_ERROR),
        ]);
    }

    public function cancel(TenantContext $ctx, string $attemptId): void
    {
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $row = $rows->find($attemptId);
        if ($row !== null && (string) $row['state'] === 'queued') {
            $rows->update($attemptId, ['state' => 'cancelled', 'result' => 'cancelled', 'ended_at' => $this->now()]);
        }
    }

    public function dispatchDue(TenantContext $ctx, int $maxConcurrent, int $callsPerMinute): int
    {
        $tenantId = $ctx->tenantId();
        $active = (int) ($this->connection->selectOne(
            "SELECT COUNT(*) AS c FROM outreach_attempts WHERE tenant_id = ? AND state = 'dialing'",
            [$tenantId],
        )['c'] ?? 0);
        $recent = (int) ($this->connection->selectOne(
            'SELECT COUNT(*) AS c FROM outreach_attempts WHERE tenant_id = ? AND started_at >= ?',
            [$tenantId, $this->clock->now()->modify('-60 seconds')->format('Y-m-d H:i:s')],
        )['c'] ?? 0);
        $budget = min(max(1, $maxConcurrent) - $active, max(1, $callsPerMinute) - $recent);
        if ($budget <= 0) {
            return 0;
        }
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $due = $rows->filter([['state', '=', 'queued'], ['not_before', '<=', $this->now()]], 'not_before', 'ASC', $budget);
        $started = 0;
        foreach ($due as $row) {
            if ($this->dial($ctx, $row)) {
                $started++;
            }
        }

        return $started;
    }

    /** Dial one queued attempt right away (test calls), ignoring pacing. */
    public function dialNow(TenantContext $ctx, string $attemptId): bool
    {
        $row = $this->factory->tenant(self::TABLE, $ctx)->find($attemptId);

        return $row !== null && (string) $row['state'] === 'queued' && $this->dial($ctx, $row);
    }

    public function reapStale(TenantContext $ctx): int
    {
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $stale = $rows->filter([['state', '=', 'dialing'], ['lease_until', '<', $this->now()]], 'lease_until', 'ASC', 200);
        foreach ($stale as $row) {
            $this->finish($ctx, $row, 'lost', 'LOST');
        }

        return count($stale);
    }

    public function attempt(TenantContext $ctx, string $attemptId): ?array
    {
        return $this->factory->tenant(self::TABLE, $ctx)->find($attemptId);
    }

    public function attempts(TenantContext $ctx, array $attemptIds): array
    {
        $attemptIds = array_values(array_filter($attemptIds, static fn ($id): bool => is_string($id) && $id !== ''));
        if ($attemptIds === []) {
            return [];
        }

        return $this->factory->tenant(self::TABLE, $ctx)->filter([['id', 'IN', $attemptIds]], 'created_at', 'ASC');
    }

    public function isSuppressed(TenantContext $ctx, string $number): bool
    {
        return $this->factory->tenant('outreach_suppressions', $ctx)->where(['address' => CallingGuard::normalizeNumber($number)]) !== [];
    }

    public function suppress(TenantContext $ctx, string $number, string $reason, string $source): void
    {
        $address = CallingGuard::normalizeNumber($number);
        if ($address === '' || $this->isSuppressed($ctx, $address)) {
            return;
        }
        $this->factory->tenant('outreach_suppressions', $ctx)->insert([
            'address' => $address,
            'reason' => substr($reason, 0, 32),
            'source' => substr($source, 0, 32),
        ]);
    }

    public function unsuppress(TenantContext $ctx, string $number): void
    {
        $rows = $this->factory->tenant('outreach_suppressions', $ctx);
        foreach ($rows->where(['address' => CallingGuard::normalizeNumber($number)]) as $row) {
            $rows->forceDelete((string) $row['id']);
        }
    }

    public function suppressions(TenantContext $ctx): array
    {
        return $this->factory->tenant('outreach_suppressions', $ctx)->filter([], 'created_at', 'DESC', 1000);
    }

    public function purge(TenantContext $ctx, int $days): int
    {
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $before = $this->clock->now()->modify('-' . max(1, $days) . ' days')->format('Y-m-d H:i:s');
        $total = 0;
        do {
            $ids = $rows->idsOlderThan('created_at', $before, 500);
            $total += $ids === [] ? 0 : $rows->purgeIds($ids);
        } while (count($ids) === 500);

        return $total;
    }

    /**
     * Called by the event consumer for every CaptainOutreach event.
     *
     * @param array<string, mixed> $payload
     */
    public function onEvent(TenantContext $ctx, string $stage, array $payload): void
    {
        $attemptId = (string) ($payload['attempt_id'] ?? '');
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $row = $rows->find($attemptId);
        if ($row === null || in_array((string) $row['state'], ['done', 'cancelled'], true)) {
            return;
        }
        $result = (string) ($payload['result'] ?? '');
        $keys = (string) ($payload['keys'] ?? '');
        $linkedid = (string) ($payload['linkedid'] ?? '');
        if ($stage === 'answered') {
            $rows->update($attemptId, array_filter([
                'answered_at' => $this->now(),
                'amd' => (string) ($payload['amd'] ?? '') ?: null,
                'linkedid' => $linkedid !== '' ? $linkedid : null,
            ], static fn ($v) => $v !== null));

            return;
        }
        if ($stage === 'result') {
            $rows->update($attemptId, ['result' => $result !== '' ? $result : null, 'keys_pressed' => $keys !== '' ? $keys : null]);
            if ($result === 'opted_out') {
                $this->suppress($ctx, (string) $row['number'], 'opted_out', 'keypad');
            }

            return;
        }
        if ($stage === 'hangup') {
            $fresh = $rows->find($attemptId) ?? $row;
            $amd = (string) (($payload['amd'] ?? '') ?: ($fresh['amd'] ?? ''));
            // Hung up before any key: a machine that ended the call is still a machine, not a person.
            $final = $result !== '' ? $result : ((string) ($fresh['result'] ?? '') ?: ($amd === 'machine' ? 'machine' : 'no_response'));
            if ($keys !== '') {
                $rows->update($attemptId, ['keys_pressed' => $keys]);
            }
            if ((string) ($payload['amd'] ?? '') !== '' && empty($fresh['amd'])) {
                $rows->update($attemptId, ['amd' => (string) $payload['amd']]);
            }
            if ($final === 'opted_out') {
                $this->suppress($ctx, (string) $row['number'], 'opted_out', 'keypad');
            }
            $this->finish($ctx, $rows->find($attemptId) ?? $fresh, $final, 'ANSWER');

            return;
        }
        if ($stage === 'dial') {
            $status = strtoupper((string) ($payload['dial_status'] ?? ''));
            if ($status === 'ANSWER' || $status === '') {
                return;
            }
            $final = match ($status) {
                'NOANSWER', 'CANCEL' => 'no_answer',
                'BUSY' => 'busy',
                default => 'failed',
            };
            if (!empty($row['answered_at'])) {
                return;
            }
            $this->finish($ctx, $row, $final, $status, (string) ($payload['cause'] ?? ''));
        }
    }

    /** @param array<string, mixed> $row */
    private function dial(TenantContext $ctx, array $row): bool
    {
        $id = (string) $row['id'];
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        if ($this->isSuppressed($ctx, (string) $row['number'])) {
            $this->finish($ctx, $row, 'suppressed', 'SUPPRESSED');

            return false;
        }
        $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
        $payload = is_array($payload) ? $payload : [];
        $vars = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
        $vars['__CAPTAIN_OR_ATTEMPT'] = $id;
        $ring = (int) ($payload['ring'] ?? 40);
        $now = $this->clock->now();
        $rows->update($id, [
            'state' => 'dialing',
            'started_at' => $now->format('Y-m-d H:i:s'),
            'lease_until' => $now->modify('+' . (self::LEASE_SECONDS + $ring) . ' seconds')->format('Y-m-d H:i:s'),
        ]);
        $ok = $this->ami->originateDialplan([
            'channel' => 'Local/' . OutreachDialplanProvider::CALL_EXTEN . '@' . OutreachDialplanProvider::CALL_CONTEXT . '/n',
            'context' => OutreachDialplanProvider::HOLD_CONTEXT,
            'exten' => 's',
            'priority' => '1',
            'callerid' => (string) ($payload['callerid'] ?? ''),
            'timeout' => ($ring + 30) * 1000,
            'action_id' => 'outreach-' . $id,
            'account' => $ctx->tenantId(),
            'variables' => $vars,
        ]);
        if (!$ok) {
            $this->finish($ctx, $rows->find($id) ?? $row, 'failed', 'ORIGINATE_FAILED');
            $this->dialAlert($ctx, true);

            return false;
        }
        $this->dialAlert($ctx, false);

        return true;
    }

    /** Raise (or clear) one alert per organization while Asterisk refuses automated calls. */
    private function dialAlert(TenantContext $ctx, bool $failing): void
    {
        $key = 'outreach:dial:' . $ctx->tenantId();
        try {
            if (!$failing) {
                $this->notifications->dismissByDedupeKey($key);

                return;
            }
            $this->notifications->publish(
                title: 'Automated calls cannot be placed',
                body: 'Asterisk refused to start reminder calls (the manager interface may be down). Calls are retried on their own; check Captain Watch and the Asterisk service if this stays.',
                severity: NotificationSeverity::Critical,
                category: 'captainremind',
                subjectTenantId: $ctx->tenantId(),
                sourceModule: 'captainremind',
                dedupeKey: $key,
                meta: ['href' => '/captain-remind'],
            );
        } catch (\Throwable) {
            // Never let alerting break dialing.
        }
    }

    /** @param array<string, mixed> $row */
    private function finish(TenantContext $ctx, array $row, string $result, string $dialStatus, string $cause = ''): void
    {
        $id = (string) $row['id'];
        $answeredAt = (string) ($row['answered_at'] ?? '');
        $seconds = 0;
        if ($answeredAt !== '') {
            $seconds = max(0, $this->clock->now()->getTimestamp() - (new DateTimeImmutable($answeredAt . ' UTC'))->getTimestamp());
        }
        $this->factory->tenant(self::TABLE, $ctx)->update($id, [
            'state' => 'done',
            'result' => $result,
            'dial_status' => substr($dialStatus, 0, 32),
            'hangup_cause' => $cause !== '' ? substr($cause, 0, 16) : null,
            'ended_at' => $this->now(),
            'seconds' => $seconds,
            'lease_until' => null,
        ]);
        $this->sink->attemptFinished(new AttemptResult(
            tenantId: $ctx->tenantId(),
            attemptId: $id,
            tag: (string) $row['request_tag'],
            result: $result,
            keys: (string) ($row['keys_pressed'] ?? ''),
            answered: $answeredAt !== '',
            amd: (string) ($row['amd'] ?? ''),
            dialStatus: $dialStatus,
            linkedid: (string) ($row['linkedid'] ?? ''),
            seconds: $seconds,
            isTest: !empty($row['is_test']),
        ));
    }

    /**
     * Channel variables for the generated dialplan. "__" makes each one follow the call through
     * the Local channels to the far end, where the script runs.
     *
     * @return array<string, mixed>
     */
    private function payload(CallRequest $r, string $slug, string $number): array
    {
        $list = static fn (array $paths): string => implode('&', array_values(array_filter(
            array_map(static fn ($p): string => str_replace([',', '&', '(', ')', "\n", "\r", ' '], '', (string) $p), $paths),
            static fn (string $p): bool => $p !== '',
        )));
        $safe = static fn (string $v, int $max): string => substr(preg_replace('/[^A-Za-z0-9_.+\-^@ ]/', '', $v) ?? '', 0, $max);
        $dialCtx = $r->dialKind === 'extension' ? EndpointName::extensions($slug) : EndpointName::outbound($slug);
        $callerNum = preg_replace('/[^0-9+]/', '', (string) $r->callerId) ?? '';
        $vars = [
            '__CAPTAIN_OR_TENANT' => $r->tenantId,
            '__CAPTAIN_NO_GREET' => '1',
            '__CAPTAIN_OR_NUMBER' => $number,
            '__CAPTAIN_OR_DIALCTX' => $dialCtx,
            '__CAPTAIN_OR_RING' => (string) max(15, min(90, $r->ringSeconds)),
            '__CAPTAIN_OR_CIDNUM' => $callerNum,
            '__CAPTAIN_OR_CIDNAME' => $safe($r->callerName, 40),
            '__CAPTAIN_OR_LANG' => $safe($r->language, 8) ?: 'en',
            '__CAPTAIN_OR_AMD' => $r->machine['mode'] === 'ignore' ? '0' : '1',
            '__CAPTAIN_OR_MACHINE' => $r->machine['mode'] === 'leave' ? $list($r->machine['play']) : '',
            '__CAPTAIN_OR_ASK' => $list([...$r->main, ...$r->menu]),
            '__CAPTAIN_OR_MENU' => $list($r->menu !== [] ? $r->menu : $r->main),
            '__CAPTAIN_OR_NOIN' => $list($r->noInput),
            '__CAPTAIN_OR_GATE' => '',
            '__CAPTAIN_OR_GATEPLAY' => '',
            '__CAPTAIN_OR_GATEFAIL' => '',
        ];
        if ($r->gate !== null && preg_match('/^\d{1,8}$/', $r->gate['expect']) === 1) {
            $vars['__CAPTAIN_OR_GATE'] = $r->gate['expect'];
            $vars['__CAPTAIN_OR_GATEPLAY'] = $list($r->gate['play']);
            $vars['__CAPTAIN_OR_GATEFAIL'] = $list($r->gate['fail']);
        }
        foreach ($r->keys as $digit => $key) {
            $digit = (string) $digit;
            if (preg_match('/^[0-9]$/', $digit) !== 1) {
                continue;
            }
            $action = in_array($key['action'], ['result', 'confirm', 'transfer', 'repeat'], true) ? $key['action'] : 'result';
            $result = $safe((string) ($key['result'] ?? ''), 32);
            $target = $action === 'transfer' ? $safe((string) ($key['target'] ?? ''), 120) : '';
            $xfer = $action === 'transfer' ? $safe((string) ($key['xfer'] ?? ''), 120) : '';
            if ($action === 'transfer' && $xfer === '' && $target === '') {
                $action = 'result';
            }
            $vars['__CAPTAIN_OR_K' . $digit] = $action . ':' . ($result !== '' ? $result : 'pressed_' . $digit) . ($target !== '' ? ':' . $target : '');
            $vars['__CAPTAIN_OR_R' . $digit] = $list($key['reply'] ?? []);
            $vars['__CAPTAIN_OR_C' . $digit] = $list($key['confirm'] ?? []);
            if ($xfer !== '') {
                $vars['__CAPTAIN_OR_X' . $digit] = $xfer;
            }
        }

        return [
            'variables' => $vars,
            'ring' => max(15, min(90, $r->ringSeconds)),
            // Always present a caller ID so the first CDR leg is not "s"; without our own number the
            // outbound route (or trunk) still decides what the far end sees.
            'callerid' => '"' . ($safe($r->callerName, 40) ?: 'Reminder') . '" <' . $callerNum . '>',
        ];
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
