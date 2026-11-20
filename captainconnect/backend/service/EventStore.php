<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Presence\PresenceBus;

/**
 * Keeps public events for 7 days, queues one webhook delivery per subscribed app and pushes the
 * event to apps connected to the live stream. Called from the event consumer; never blocks on apps.
 */
final class EventStore
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly PresenceBus $bus,
    ) {
    }

    /**
     * @param array{type: string, call_id: ?string, data: array<string, mixed>} $ev
     * @return string|null the event id, or null when no app wants it
     */
    public function record(TenantContext $ctx, array $ev, string $occurredAt): ?string
    {
        $apps = $this->subscribers($ctx, $ev['type']);
        if ($apps === []) {
            return null;
        }
        $id = Ulid::monotonic();
        $seq = $ev['call_id'] !== null
            ? 1 + $this->factory->tenant('captainconnect_events', $ctx)->count([['call_id', '=', $ev['call_id']]])
            : 0;
        $this->factory->tenant('captainconnect_events', $ctx)->insert([
            'id' => $id,
            'event_id' => 'evt_' . strtolower($id),
            'type' => $ev['type'],
            'call_id' => $ev['call_id'],
            'seq' => $seq,
            'occurred_at' => $occurredAt,
            'data' => json_encode($ev['data'], JSON_UNESCAPED_UNICODE),
        ]);
        $deliveries = $this->factory->tenant('captainconnect_deliveries', $ctx);
        $live = ['plain' => [], 'masked' => []];
        foreach ($apps as $app) {
            if ((string) ($app['webhook_url'] ?? '') !== '') {
                $deliveries->insert(['event_ref' => $id, 'app_id' => (string) $app['id'], 'attempts' => 0, 'status' => 'pending', 'next_at' => gmdate('Y-m-d H:i:s')]);
            }
            $live[(bool) $app['mask_numbers'] ? 'masked' : 'plain'][] = (string) $app['id'];
        }
        $row = ['id' => $id, 'event_id' => 'evt_' . strtolower($id), 'type' => $ev['type'], 'seq' => $seq, 'occurred_at' => $occurredAt, 'data' => $ev['data']];
        foreach ($live as $kind => $ids) {
            if ($ids === []) {
                continue;
            }
            try {
                $this->bus->fanout((string) $ctx->tenantId(), [
                    'topic' => 'connect.event',
                    'app_ids' => $ids,
                    'event' => self::envelope($row, $kind === 'masked'),
                ]);
            } catch (\Throwable) {
                // Live stream is best effort; apps catch up with GET /events?after=.
            }
        }

        return 'evt_' . strtolower($id);
    }

    /**
     * Events after a cursor, oldest first (for apps catching up after a disconnect).
     *
     * @param list<string> $types
     * @return list<array<string, mixed>>
     */
    public function after(TenantContext $ctx, string $after, array $types, int $limit, bool $mask): array
    {
        $where = 'tenant_id = ?';
        $params = [(string) $ctx->tenantId()];
        $cursor = strtoupper(preg_replace('/^evt_/', '', $after) ?? '');
        if ($cursor !== '' && Ulid::isValid($cursor)) {
            $where .= ' AND id > ?';
            $params[] = $cursor;
        } else {
            $where .= ' AND occurred_at >= ?';
            $params[] = gmdate('Y-m-d H:i:s', time() - 3600);
        }
        if ($types !== []) {
            $where .= ' AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            array_push($params, ...$types);
        }
        $rows = $this->connection->select('SELECT * FROM captainconnect_events WHERE ' . $where . ' ORDER BY id ASC LIMIT ' . max(1, min(500, $limit)), $params);

        return array_map(fn (array $r): array => self::envelope($r, $mask), $rows);
    }

    /** @return array<string, mixed> */
    public static function envelope(array $row, bool $mask): array
    {
        $data = is_string($row['data']) ? (json_decode($row['data'], true) ?: []) : (array) $row['data'];
        if ($mask) {
            foreach (['from', 'to', 'who'] as $k) {
                if (isset($data[$k]) && is_string($data[$k]) && strlen(preg_replace('/\D/', '', $data[$k]) ?? '') > 4) {
                    $data[$k] = str_repeat('•', max(0, strlen($data[$k]) - 4)) . substr($data[$k], -4);
                }
            }
        }
        $ts = strtotime((string) $row['occurred_at'] . ' UTC');

        return [
            'id' => (string) $row['event_id'],
            'type' => (string) $row['type'],
            'version' => 1,
            'sequence' => (int) $row['seq'],
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $ts !== false ? $ts : time()),
            'data' => $data,
        ];
    }

    /** Enabled apps allowed to receive events that subscribed to this type (no filter = all). */
    private function subscribers(TenantContext $ctx, string $type): array
    {
        $out = [];
        foreach ($this->factory->tenant('captainconnect_apps', $ctx)->where(['enabled' => 1]) as $app) {
            $abilities = json_decode((string) $app['abilities'], true) ?: [];
            if (!in_array('events', $abilities, true) && $type !== 'app.test') {
                continue;
            }
            $types = json_decode((string) $app['event_types'], true) ?: [];
            if ($types === [] || in_array($type, $types, true)) {
                $out[] = $app;
            }
        }

        return $out;
    }
}
