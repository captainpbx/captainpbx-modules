<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;

/**
 * Sends queued webhook deliveries, retries failures with growing gaps, turns an app off after three
 * days of failures (with an alert), builds cdr.completed events and removes old history.
 */
final class DeliveryRunner
{
    /** Seconds to wait before attempt N+1 (about 2 days in total). */
    public const RETRY = [5, 30, 120, 600, 1800, 3600, 10800, 21600, 43200, 86400];

    public const DISABLE_AFTER = 3 * 86400;

    public const KEEP_DAYS = 7;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly WebhookSender $sender,
        private readonly EventStore $events,
        private readonly NotificationCenter $alerts,
        private readonly SigningSecrets $secrets,
    ) {
    }

    /** Tests only: a fixed clock. */
    public ?\Closure $clock = null;

    /** @return array{sent: int, failed: int} */
    public function deliver(TenantContext $ctx, int $limit = 200): array
    {
        $now = $this->now();
        $tid = (string) $ctx->tenantId();
        $rows = $this->connection->select(
            'SELECT d.id AS delivery_id, d.app_id, d.attempts, e.event_id, e.type, e.seq, e.occurred_at, e.data, a.webhook_url, a.secret, a.prev_secret, a.mask_numbers, a.enabled, a.failing_since'
            . ' FROM captainconnect_deliveries d'
            . ' JOIN captainconnect_events e ON e.id = d.event_ref AND e.tenant_id = d.tenant_id'
            . ' JOIN captainconnect_apps a ON a.id = d.app_id AND a.tenant_id = d.tenant_id'
            . " WHERE d.tenant_id = ? AND d.status = 'pending' AND d.next_at <= ?"
            . ' ORDER BY d.event_ref ASC, d.id ASC LIMIT ' . max(1, $limit),
            [$tid, gmdate('Y-m-d H:i:s', $now)],
        );
        $deliveries = $this->factory->tenant('captainconnect_deliveries', $ctx);
        $apps = $this->factory->tenant('captainconnect_apps', $ctx);
        $down = [];
        $sent = 0;
        $failed = 0;
        foreach ($rows as $r) {
            $appId = (string) $r['app_id'];
            if (!(bool) $r['enabled'] || (string) ($r['webhook_url'] ?? '') === '') {
                $deliveries->update((string) $r['delivery_id'], ['status' => 'skipped', 'last_at' => gmdate('Y-m-d H:i:s', $now)]);
                continue;
            }
            if (isset($down[$appId])) {
                // The app failed earlier in this pass: keep order, try again with its next retry.
                $deliveries->update((string) $r['delivery_id'], ['next_at' => $down[$appId]]);
                continue;
            }
            $result = $this->sender->send((string) $r['webhook_url'], (string) $this->secrets->open((string) $r['secret']), EventStore::envelope($r, (bool) $r['mask_numbers']), $this->secrets->open($r['prev_secret'] !== null ? (string) $r['prev_secret'] : null));
            $attempts = (int) $r['attempts'] + 1;
            $stamp = gmdate('Y-m-d H:i:s', $now);
            if ($result['ok']) {
                ++$sent;
                $deliveries->update((string) $r['delivery_id'], ['status' => 'delivered', 'attempts' => $attempts, 'http_code' => $result['http_code'], 'latency_ms' => $result['latency_ms'], 'error' => null, 'last_at' => $stamp]);
                $apps->update($appId, ['last_success_at' => $stamp, 'failing_since' => null, 'last_error' => null]);
                continue;
            }
            ++$failed;
            $error = mb_substr($result['error'] !== '' ? $result['error'] : 'HTTP ' . $result['http_code'], 0, 255);
            $gap = self::RETRY[$attempts - 1] ?? null;
            $next = $gap === null ? null : gmdate('Y-m-d H:i:s', $now + $gap);
            $deliveries->update((string) $r['delivery_id'], [
                'status' => $next === null ? 'failed' : 'pending',
                'attempts' => $attempts,
                'next_at' => $next ?? $stamp,
                'http_code' => $result['http_code'],
                'latency_ms' => $result['latency_ms'],
                'error' => $error,
                'last_at' => $stamp,
            ]);
            $down[$appId] = $next ?? $stamp;
            $since = $r['failing_since'] !== null ? strtotime((string) $r['failing_since'] . ' UTC') : false;
            if ($since === false) {
                $apps->update($appId, ['failing_since' => $stamp, 'last_error' => $error]);
            } elseif ($now - $since >= self::DISABLE_AFTER) {
                $this->turnOff($ctx, $appId, $error);
            } else {
                $apps->update($appId, ['last_error' => $error]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** Send a failed or waiting delivery again now. */
    public function retry(TenantContext $ctx, string $deliveryId): void
    {
        $this->factory->tenant('captainconnect_deliveries', $ctx)->update($deliveryId, [
            'status' => 'pending',
            'next_at' => gmdate('Y-m-d H:i:s', $this->now()),
        ]);
    }

    /** One cdr.completed event per finished call record (written a few seconds after the call ends). */
    public function callRecords(TenantContext $ctx): int
    {
        $tid = (string) $ctx->tenantId();
        $settings = $this->factory->tenant('captainconnect_state', $ctx);
        $row = $settings->filter([], 'id', 'ASC', 1)[0] ?? null;
        $now = $this->now();
        $cursor = $row !== null && $row['cdr_cursor'] !== null ? (string) $row['cdr_cursor'] : gmdate('Y-m-d H:i:s', $now - 120);
        try {
            $records = $this->connection->select(
                'SELECT * FROM cdr_records WHERE tenant_id = ? AND end_at > ? AND end_at <= ? ORDER BY end_at ASC LIMIT 200',
                [$tid, $cursor, gmdate('Y-m-d H:i:s', $now - 10)],
            );
        } catch (\Throwable) {
            return 0;
        }
        $n = 0;
        $last = $cursor;
        foreach ($records as $c) {
            $last = (string) $c['end_at'];
            $iso = static fn (mixed $v): ?string => $v === null || $v === '' ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $v . ' UTC'));
            $this->events->record($ctx, ['type' => 'cdr.completed', 'call_id' => (string) $c['linkedid'], 'data' => [
                'call_id' => (string) $c['linkedid'],
                'from' => (string) $c['source'],
                'to' => (string) $c['destination'],
                'direction' => (string) ($c['direction'] ?? ''),
                'did' => (string) ($c['did'] ?? ''),
                'started_at' => $iso($c['start_at']),
                'answered_at' => $iso($c['answer_at']),
                'ended_at' => $iso($c['end_at']),
                'duration' => (int) $c['duration'],
                'talk_seconds' => (int) $c['billsec'],
                'result' => (string) $c['disposition'],
                'hangup_cause' => (string) ($c['hangup_cause'] ?? ''),
                'recording' => ($c['recording_uniqueid'] ?? null) !== null || ($c['recording_relative'] ?? null) !== null,
            ]], (string) $c['end_at']);
            ++$n;
        }
        if ($row === null) {
            $settings->insert(['cdr_cursor' => $last, 'local_key' => null]);
        } elseif ($last !== $cursor) {
            $settings->update((string) $row['id'], ['cdr_cursor' => $last]);
        }

        return $n;
    }

    /** Removes events and deliveries older than seven days. */
    public function cleanUp(TenantContext $ctx): void
    {
        $before = gmdate('Y-m-d H:i:s', $this->now() - self::KEEP_DAYS * 86400);
        $tid = (string) $ctx->tenantId();
        $this->connection->execute('DELETE FROM captainconnect_deliveries WHERE tenant_id = ? AND created_at < ?', [$tid, $before]);
        $this->connection->execute('DELETE FROM captainconnect_events WHERE tenant_id = ? AND created_at < ?', [$tid, $before]);
        $this->connection->execute('DELETE FROM captainconnect_media WHERE tenant_id = ? AND created_at < ?', [$tid, $before]);
    }

    private function turnOff(TenantContext $ctx, string $appId, string $error): void
    {
        $app = $this->factory->tenant('captainconnect_apps', $ctx)->find($appId);
        $this->factory->tenant('captainconnect_apps', $ctx)->update($appId, ['enabled' => 0, 'last_error' => $error]);
        $this->connection->execute(
            "UPDATE captainconnect_deliveries SET status = 'skipped' WHERE tenant_id = ? AND app_id = ? AND status = 'pending'",
            [(string) $ctx->tenantId(), $appId],
        );
        try {
            $this->alerts->publish(
                title: 'Captain Connect app turned off: ' . (string) ($app['name'] ?? ''),
                body: 'Its webhook address has failed for three days (' . $error . '). Fix the address, then turn the app back on.',
                severity: NotificationSeverity::Warning,
                category: 'captainconnect',
                subjectTenantId: (string) $ctx->tenantId(),
                sourceModule: 'captainconnect',
                dedupeKey: 'captainconnect:app-off:' . $appId,
                meta: ['href' => '/captain-connect'],
            );
        } catch (\Throwable) {
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
