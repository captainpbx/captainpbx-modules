<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Events;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ConferenceFactConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if (!in_array($event->type, ['call.conference', 'call.conference_end', 'conference.session.start', 'conference.session.end'], true)) {
            return;
        }
        try {
            $this->apply($event);
        } catch (\Throwable) {
            // Never fail AMI/CEL ingest for a conference fact write.
        }
    }

    private function apply(DomainEvent $event): void
    {
        $ctx = TenantContext::forTenant($event->tenantId);
        $bridge = $this->bridgeName($event);
        $slug = $this->tenants->slug($event->tenantId) ?? '';
        $number = $this->roomNumber($slug, $bridge, (string) ($event->payload['exten'] ?? ''));
        $room = $this->room($ctx, $number);
        $when = $this->stamp((string) $event->ts);
        if ($event->type === 'conference.session.start' || $event->type === 'call.conference') {
            $sessionId = $this->openSession($ctx, $room, $number, $bridge !== '' ? $bridge : EndpointName::conferenceBridge($slug, $number), $when);
            if ($event->type === 'call.conference' && $sessionId !== '') {
                $this->join($ctx, $sessionId, $event, $when);
            }

            return;
        }
        $sessionId = $this->latestOpen($ctx, $bridge, $number);
        if ($sessionId === null) {
            return;
        }
        if ($event->type === 'call.conference_end') {
            $this->leave($ctx, $sessionId, $event, $when);
        }
        if ($event->type === 'conference.session.end') {
            $this->factory->tenant('conference_sessions', $ctx)->update($sessionId, ['ended_at' => $when]);
        }
    }

    private function bridgeName(DomainEvent $event): string
    {
        $bridge = trim((string) ($event->payload['conference'] ?? ''));
        if ($bridge !== '') {
            return $bridge;
        }
        $appdata = trim((string) ($event->payload['appdata'] ?? ''));
        $first = trim(explode(',', $appdata, 2)[0]);

        return preg_match('/^conf-.+-\d{2,8}$/', $first) === 1 ? $first : '';
    }

    private function stamp(string $value): string
    {
        $value = trim(str_replace('T', ' ', $value));
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $value, $m) === 1) {
            return $m[1];
        }

        return $value !== '' ? $value : gmdate('Y-m-d H:i:s');
    }

    private function roomNumber(string $slug, string $bridge, string $exten): string
    {
        $prefix = 'conf-' . $slug . '-';
        if ($slug !== '' && str_starts_with($bridge, $prefix)) {
            return substr($bridge, strlen($prefix));
        }
        $digits = preg_replace('/\D/', '', $exten) ?? '';

        return $digits;
    }

    /** @return array<string, mixed>|null */
    private function room(TenantContext $ctx, string $number): ?array
    {
        if ($number === '') {
            return null;
        }
        $rows = $this->factory->tenant('conference_rooms', $ctx)->where(['number' => $number]);

        return $rows[0] ?? null;
    }

    /** @param array<string, mixed>|null $room */
    private function openSession(TenantContext $ctx, ?array $room, string $number, string $bridge, string $when): string
    {
        $open = $this->latestOpen($ctx, $bridge, $number);
        if ($open !== null) {
            return $open;
        }
        try {
            return $this->factory->tenant('conference_sessions', $ctx)->insert([
                'room_id' => $room['id'] ?? null,
                'room_number' => $number,
                'room_name' => (string) ($room['name'] ?? $number),
                'started_at' => $when,
                'ended_at' => null,
                'peak' => 1,
                'recording_relative' => null,
                'asterisk_conference' => $bridge,
            ]);
        } catch (\Throwable) {
            return $this->latestOpen($ctx, $bridge, $number) ?? '';
        }
    }

    private function latestOpen(TenantContext $ctx, string $bridge, string $number): ?string
    {
        $best = null;
        $bestStart = '';
        foreach ($this->factory->tenant('conference_sessions', $ctx)->all() as $row) {
            if ((string) ($row['ended_at'] ?? '') !== '') {
                continue;
            }
            $match = ($bridge !== '' && (string) ($row['asterisk_conference'] ?? '') === $bridge)
                || ($number !== '' && (string) ($row['room_number'] ?? '') === $number);
            if (!$match) {
                continue;
            }
            $start = (string) ($row['started_at'] ?? '');
            if ($best === null || $start >= $bestStart) {
                $best = (string) $row['id'];
                $bestStart = $start;
            }
        }

        return $best;
    }

    private function join(TenantContext $ctx, string $sessionId, DomainEvent $event, string $when): void
    {
        $unique = trim((string) ($event->payload['uniqueid'] ?? ''));
        if ($unique === '') {
            return;
        }
        $existing = $this->factory->tenant('conference_participants', $ctx)->where([
            'session_id' => $sessionId,
            'uniqueid' => $unique,
        ]);
        if ($existing !== []) {
            return;
        }
        $role = strtolower((string) ($event->payload['role'] ?? 'user'));
        if ($role !== 'admin') {
            $role = 'user';
        }
        try {
            $this->factory->tenant('conference_participants', $ctx)->insert([
                'session_id' => $sessionId,
                'linkedid' => $this->clip((string) ($event->payload['linkedid'] ?? ''), 80),
                'uniqueid' => mb_substr($unique, 0, 80),
                'caller' => $this->clip((string) ($event->payload['cid_num'] ?? ''), 64),
                'role' => $role,
                'joined_at' => $when,
                'left_at' => null,
                'talk_seconds' => 0,
            ]);
        } catch (\Throwable) {
            return;
        }
        $session = $this->factory->tenant('conference_sessions', $ctx)->find($sessionId);
        if ($session === null) {
            return;
        }
        $count = count($this->factory->tenant('conference_participants', $ctx)->where(['session_id' => $sessionId]));
        $peak = max((int) ($session['peak'] ?? 0), $count);
        $this->factory->tenant('conference_sessions', $ctx)->update($sessionId, ['peak' => $peak]);
    }

    private function leave(TenantContext $ctx, string $sessionId, DomainEvent $event, string $when): void
    {
        $unique = trim((string) ($event->payload['uniqueid'] ?? ''));
        if ($unique === '') {
            return;
        }
        foreach ($this->factory->tenant('conference_participants', $ctx)->where([
            'session_id' => $sessionId,
            'uniqueid' => $unique,
        ]) as $row) {
            if ((string) ($row['left_at'] ?? '') !== '') {
                continue;
            }
            $this->factory->tenant('conference_participants', $ctx)->update((string) $row['id'], ['left_at' => $when]);
        }
    }

    private function clip(string $value, int $len): ?string
    {
        $value = trim($value);

        return $value !== '' ? mb_substr($value, 0, $len) : null;
    }
}
