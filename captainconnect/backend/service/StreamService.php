<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Cache\SharedStore;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Live call audio to apps. The phone system sends the call audio to the local media bridge, which
 * opens the app's WebSocket and speaks the standard JSON media-stream format (connected, start,
 * media, dtmf, mark, stop; the app may send media, mark and clear back when it may talk).
 */
final class StreamService
{
    public const BRIDGE = '127.0.0.1:9093';

    public const EVENTS_LIST = 'connect-media-events';

    /** Concurrent streams per organization. */
    public const MAX_PER_TENANT = 50;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SharedStore $store,
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
        private readonly EventStore $events,
        private readonly SigningSecrets $secrets,
    ) {
    }

    public static function sessionKey(string $sessionId): string
    {
        return 'connect-media:' . $sessionId;
    }

    /**
     * Prepares one stream and returns its session id (the id the phone system gives the bridge).
     *
     * @param array{call_id: string, from: string, to: string} $call
     */
    public function prepare(TenantContext $ctx, string $flowId, array $call): string
    {
        $flow = $this->factory->tenant('captainconnect_flows', $ctx)->find($flowId);
        if ($flow === null || !(bool) $flow['enabled'] || !in_array((string) $flow['kind'], ['listen', 'talk'], true)) {
            throw new NotFoundException('Live audio is not set up or is turned off.');
        }
        $app = $this->factory->tenant('captainconnect_apps', $ctx)->find((string) $flow['app_id']);
        if ($app === null || !(bool) $app['enabled']) {
            throw new NotFoundException('The app is turned off.');
        }
        $media = $this->factory->tenant('captainconnect_media', $ctx);
        if ($media->count([['status', 'IN', ['starting', 'streaming']], ['created_at', '>=', gmdate('Y-m-d H:i:s', time() - 6 * 3600)]]) >= self::MAX_PER_TENANT) {
            throw new ConflictException('Too many live audio streams at once for this organization.');
        }
        $session = self::uuid();
        $streamId = 'ms_' . str_replace('-', '', $session);
        $ts = (string) time();
        $mode = (string) $flow['kind'];
        $media->insert([
            'session_id' => $session,
            'flow_id' => (string) $flow['id'],
            'app_id' => (string) $app['id'],
            'call_id' => $call['call_id'] !== '' ? $call['call_id'] : null,
            'mode' => $mode,
            'status' => 'starting',
            'seconds' => 0,
        ]);
        $this->store->put(self::sessionKey($session), [
            'tenant_id' => (string) $ctx->tenantId(),
            'stream_id' => $streamId,
            'call_id' => $call['call_id'],
            'from' => (bool) $app['mask_numbers'] ? self::mask($call['from']) : $call['from'],
            'to' => $call['to'],
            'mode' => $mode,
            'url' => (string) $flow['url'],
            'name' => (string) $flow['name'],
            // The bridge never sees the app secret: it gets the ready-made signature headers.
            'headers' => [
                'webhook-id' => $streamId,
                'webhook-timestamp' => $ts,
                'webhook-signature' => WebhookSender::sign((string) $this->secrets->open((string) $app['secret']), $streamId, $ts, ''),
            ],
        ], 600);

        return $session;
    }

    /** Listen-only copy of a live call's audio (the call carries on as normal). */
    public function listen(TenantContext $ctx, string $flowId, string $channel, array $call): string
    {
        if (preg_match('#^[A-Za-z]+/[A-Za-z0-9@._:+-]+(;[12])?$#', $channel) !== 1) {
            throw new NotFoundException('Unknown call channel.');
        }
        $session = $this->prepare($ctx, $flowId, $call);
        $slug = (string) $this->tenants->slug((string) $ctx->tenantId());
        $ok = $this->ami->originateApplication([
            'channel' => 'Local/' . $session . '@cx-' . $slug . '-media/n',
            'application' => 'ChanSpy',
            'data' => $channel . ',qE',
            'callerid' => '"Live audio" <0>',
            'timeout' => 10000,
        ]);
        if (!$ok) {
            $this->finish($ctx, $session, 'failed', 0, 'The phone system did not start the stream.');
            throw new ConflictException('The phone system did not start the stream.');
        }

        return $session;
    }

    /** Stops a stream: the bridge closes the app's WebSocket and the call carries on. */
    public function stop(TenantContext $ctx, string $callId): int
    {
        $n = 0;
        foreach ($this->factory->tenant('captainconnect_media', $ctx)->filter([['call_id', '=', $callId], ['status', 'IN', ['starting', 'streaming']]]) as $m) {
            $this->store->put('connect-media-stop:' . (string) $m['session_id'], ['stop' => true], 120);
            ++$n;
        }

        return $n;
    }

    /** Status reports from the media bridge → stream rows and media_stream.* events. */
    public function drainBridgeEvents(): int
    {
        $n = 0;
        foreach ($this->store->drain(self::EVENTS_LIST, 500) as $e) {
            $tid = (string) ($e['tenant_id'] ?? '');
            $session = (string) ($e['session_id'] ?? '');
            if ($tid === '' || $session === '') {
                continue;
            }
            $ctx = TenantContext::forTenant($tid);
            $row = $this->factory->tenant('captainconnect_media', $ctx)->where(['session_id' => $session])[0] ?? null;
            if ($row === null) {
                continue;
            }
            $streamId = 'ms_' . str_replace('-', '', $session);
            if (($e['event'] ?? '') === 'started') {
                $this->factory->tenant('captainconnect_media', $ctx)->update((string) $row['id'], ['status' => 'streaming', 'started_at' => gmdate('Y-m-d H:i:s')]);
                $this->events->record($ctx, ['type' => 'media_stream.started', 'call_id' => $row['call_id'], 'data' => ['call_id' => (string) $row['call_id'], 'stream_id' => $streamId, 'mode' => (string) $row['mode']]], gmdate('Y-m-d H:i:s'));
            } else {
                $this->finish($ctx, $session, ($e['error'] ?? '') !== '' ? 'failed' : 'ended', (int) ($e['seconds'] ?? 0), (string) ($e['error'] ?? ''));
            }
            ++$n;
        }

        return $n;
    }

    /** Streams the phone system never connected (call ended first, bridge down) are closed after 10 minutes. */
    public function expireStale(TenantContext $ctx): int
    {
        $n = 0;
        $media = $this->factory->tenant('captainconnect_media', $ctx);
        foreach ($media->filter([['status', '=', 'starting'], ['created_at', '<', gmdate('Y-m-d H:i:s', time() - 600)]]) as $m) {
            $media->update((string) $m['id'], ['status' => 'failed', 'ended_at' => gmdate('Y-m-d H:i:s'), 'error' => 'The stream never connected.']);
            $this->store->delete(self::sessionKey((string) $m['session_id']));
            ++$n;
        }

        return $n;
    }

    /** @return list<array<string, mixed>> recent streams for the Live audio tab */
    public function recent(TenantContext $ctx, int $limit = 50): array
    {
        return array_map(static fn (array $r): array => [
            'stream_id' => 'ms_' . str_replace('-', '', (string) $r['session_id']),
            'flow_id' => (string) $r['flow_id'],
            'call_id' => (string) ($r['call_id'] ?? ''),
            'mode' => (string) $r['mode'],
            'status' => (string) $r['status'],
            'seconds' => (int) $r['seconds'],
            'error' => (string) ($r['error'] ?? ''),
            'created_at' => (string) $r['created_at'],
        ], $this->factory->tenant('captainconnect_media', $ctx)->filter([], 'created_at', 'DESC', $limit));
    }

    private function finish(TenantContext $ctx, string $session, string $status, int $seconds, string $error): void
    {
        $media = $this->factory->tenant('captainconnect_media', $ctx);
        $row = $media->where(['session_id' => $session])[0] ?? null;
        if ($row === null || in_array((string) $row['status'], ['ended', 'failed'], true)) {
            return;
        }
        $media->update((string) $row['id'], ['status' => $status, 'ended_at' => gmdate('Y-m-d H:i:s'), 'seconds' => max(0, $seconds), 'error' => $error !== '' ? mb_substr($error, 0, 255) : null]);
        $this->store->delete(self::sessionKey($session));
        if ((string) $row['status'] === 'streaming' || $seconds > 0) {
            $this->events->record($ctx, ['type' => 'media_stream.stopped', 'call_id' => $row['call_id'], 'data' => array_filter([
                'call_id' => (string) $row['call_id'],
                'stream_id' => 'ms_' . str_replace('-', '', $session),
                'seconds' => $seconds,
                'error' => $error !== '' ? $error : null,
            ], static fn (mixed $v): bool => $v !== null)], gmdate('Y-m-d H:i:s'));
        }
    }

    private static function mask(string $n): string
    {
        return strlen($n) > 4 ? str_repeat('•', strlen($n) - 4) . substr($n, -4) : $n;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }
}
