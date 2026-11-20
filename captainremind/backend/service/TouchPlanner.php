<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Works out when each call of a reminder happens. Runs on every change, so moving a due date or
 * editing a type's schedule simply re-plans; calls already made are kept.
 */
final class TouchPlanner
{
    /** Responses after which no more reminder calls are made, whatever the type says. */
    public const CLOSED = ['cancelled', 'opted_out', 'wrong_person', 'cannot_attend', 'not_renewing'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $schedule list of {offset_minutes, at}
     * @return list<array{step: int, at: DateTimeImmutable}> UTC times, oldest first, past steps dropped
     */
    public static function times(array $schedule, DateTimeImmutable $dueUtc, string $timezone, DateTimeImmutable $nowUtc): array
    {
        try {
            $tz = new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
        }
        $utc = new DateTimeZone('UTC');
        $out = [];
        $seen = [];
        $late = false;
        foreach (array_values($schedule) as $i => $step) {
            $offset = (int) ($step['offset_minutes'] ?? 0);
            $when = $dueUtc->modify(($offset >= 0 ? '+' : '') . $offset . ' minutes');
            $at = (string) ($step['at'] ?? '');
            if ($at !== '' && preg_match('/^(\d{2}):(\d{2})$/', $at, $m) === 1) {
                $when = $when->setTimezone($tz)->setTime((int) $m[1], (int) $m[2])->setTimezone($utc);
            }
            if ($offset <= 0 && $when > $dueUtc) {
                // "1 day before at 10:00" for a 09:00 appointment would land after it; skip.
                continue;
            }
            if ($when < $nowUtc->modify('-5 minutes')) {
                $late = true;
                continue;
            }
            $key = $when->format('Y-m-d H:i');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['step' => $i, 'at' => $when];
        }
        // Added too late for every planned call but still ahead: remind once, now.
        if ($out === [] && $late && $dueUtc > $nowUtc) {
            $out[] = ['step' => count($schedule) - 1, 'at' => $nowUtc];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $reminder row
     * @param array<string, mixed> $type public type
     */
    public function plan(TenantContext $ctx, array $reminder, array $type): void
    {
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        $reminderId = (string) $reminder['id'];
        $existing = $touches->where(['reminder_id' => $reminderId]);
        $kept = [];
        foreach ($existing as $t) {
            if ((string) $t['state'] === 'planned' && (string) $t['purpose'] === 'remind') {
                $touches->forceDelete((string) $t['id']);
                continue;
            }
            if ((string) $t['purpose'] === 'remind') {
                $kept[(int) $t['step']] = true;
            }
        }
        if (!$this->shouldCall($reminder, $type)) {
            return;
        }
        $now = $this->clock->now();
        $due = new DateTimeImmutable((string) $reminder['due_at'] . ' UTC');
        foreach (self::times($type['schedule'] ?? [], $due, (string) $reminder['timezone'], $now) as $slot) {
            if (isset($kept[$slot['step']])) {
                continue;
            }
            $at = $slot['at']->format('Y-m-d H:i:s');
            $touches->insert([
                'reminder_id' => $reminderId,
                'step' => $slot['step'],
                'phone_index' => 0,
                'purpose' => 'remind',
                'due_at' => $at,
                'next_try_at' => $at,
                'state' => 'planned',
                'attempts' => 0,
            ]);
        }
    }

    public function replan(TenantContext $ctx, string $reminderId): void
    {
        $reminder = $this->factory->tenant('captainremind_reminders', $ctx)->find($reminderId);
        if ($reminder === null) {
            return;
        }
        $type = $this->type($ctx, (string) $reminder['type_id']);
        if ($type !== null) {
            $this->plan($ctx, $reminder, $type);
        }
    }

    public function replanType(TenantContext $ctx, string $typeId): void
    {
        $type = $this->type($ctx, $typeId);
        if ($type === null) {
            return;
        }
        $upcoming = $this->factory->tenant('captainremind_reminders', $ctx)->filter(
            [['type_id', '=', $typeId], ['due_at', '>=', $this->clock->now()->format('Y-m-d H:i:s')]],
            'due_at',
            'ASC',
            5000,
        );
        foreach ($upcoming as $reminder) {
            $this->plan($ctx, $reminder, $type);
        }
    }

    /** Stop every call still waiting for this reminder. */
    public function cancelPending(TenantContext $ctx, string $reminderId, string $reason): void
    {
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        foreach ($touches->where(['reminder_id' => $reminderId, 'state' => 'planned']) as $t) {
            $touches->update((string) $t['id'], ['state' => 'skipped', 'skip_reason' => substr($reason, 0, 32)]);
        }
    }

    /**
     * @param array<string, mixed> $reminder
     * @param array<string, mixed> $type
     */
    public function shouldCall(array $reminder, array $type): bool
    {
        if (!empty($reminder['paused']) || !empty($type['paused'])) {
            return false;
        }
        $response = (string) ($reminder['response'] ?? '');
        if (in_array($response, self::CLOSED, true)) {
            return false;
        }
        if ($response !== '' && !empty($type['rules']['stop_when_confirmed']) && self::isKeyResponse($type, $response)) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $type */
    public static function isKeyResponse(array $type, string $response): bool
    {
        foreach ($type['keys'] ?? [] as $k) {
            if ((string) ($k['response'] ?? '') === $response) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function type(TenantContext $ctx, string $typeId): ?array
    {
        $row = $this->factory->tenant('captainremind_types', $ctx)->find($typeId);
        if ($row === null) {
            return null;
        }
        $d = static fn (string $k): array => is_array($x = json_decode((string) ($row[$k] ?? '[]'), true)) ? $x : [];

        return [
            'id' => (string) $row['id'],
            'paused' => !empty($row['paused']),
            'keys' => $d('keys_map'),
            'schedule' => $d('schedule'),
            'rules' => $d('rules'),
        ];
    }
}
