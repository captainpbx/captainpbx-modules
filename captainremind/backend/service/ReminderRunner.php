<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachRefused;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The scheduler's work for one tenant: create the next recurring reminder, hand due calls to the
 * engine, let the engine dial within its pacing limits, and close calls that never reported back.
 */
final class ReminderRunner
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TypeService $types,
        private readonly CaptainRemindSettingsService $settings,
        private readonly TouchPlanner $planner,
        private readonly ScriptBuilder $scripts,
        private readonly OutreachDispatcher $dispatcher,
        private readonly StaffAlerts $alerts,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{queued: int, dialed: int, reaped: int, spawned: int} */
    public function tick(TenantContext $ctx, bool $housekeeping): array
    {
        $settings = $this->settings->get($ctx);
        $spawned = $housekeeping ? $this->spawnRecurring($ctx) : 0;
        $queued = $settings['paused'] ? 0 : $this->queueDue($ctx, $settings);
        $dialed = $settings['paused'] ? 0 : $this->dispatcher->dispatchDue($ctx, (int) $settings['max_concurrent'], (int) $settings['calls_per_minute']);
        $reaped = $this->dispatcher->reapStale($ctx);

        return ['queued' => $queued, 'dialed' => $dialed, 'reaped' => $reaped, 'spawned' => $spawned];
    }

    /** @param array<string, mixed> $settings */
    private function queueDue(TenantContext $ctx, array $settings): int
    {
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        $due = $touches->filter([['state', '=', 'planned'], ['next_try_at', '<=', $this->now()]], 'next_try_at', 'ASC', 50);
        $reminders = $this->factory->tenant('captainremind_reminders', $ctx);
        $types = [];
        $queued = 0;
        $voiceDown = false;
        foreach ($due as $touch) {
            $reminder = $reminders->find((string) $touch['reminder_id']);
            if ($reminder === null) {
                $touches->forceDelete((string) $touch['id']);
                continue;
            }
            $typeId = (string) $reminder['type_id'];
            $types[$typeId] ??= $this->safeType($ctx, $typeId);
            $type = $types[$typeId];
            if ($type === null || !$this->planner->shouldCall($reminder, $type)) {
                $touches->update((string) $touch['id'], ['state' => 'skipped', 'skip_reason' => $type === null ? 'no_type' : 'stopped']);
                continue;
            }
            if (!empty($settings['require_consent']) && (string) ($reminder['consent'] ?? '') !== 'yes') {
                $touches->update((string) $touch['id'], ['state' => 'skipped', 'skip_reason' => 'no_consent']);
                continue;
            }
            $phones = json_decode((string) ($reminder['phones'] ?? '[]'), true);
            $phones = is_array($phones) ? array_values($phones) : [];
            if ($phones === []) {
                $touches->update((string) $touch['id'], ['state' => 'skipped', 'skip_reason' => 'no_phone']);
                continue;
            }
            $number = (string) ($phones[(int) $touch['phone_index'] % count($phones)] ?? $phones[0]);
            $vars = json_decode((string) ($reminder['variables'] ?? '{}'), true);
            $language = (string) (($reminder['language'] ?? '') ?: $type['language']);
            $values = $this->scripts->values($settings, (string) $reminder['contact_name'], (string) $reminder['due_at'], (string) $reminder['timezone'], $language, is_array($vars) ? $vars : []);
            try {
                $request = $this->scripts->request($ctx, ['language' => $language] + $type, $settings, $values, 'remind:' . $touch['id'], $number, 'pstn', (string) $reminder['timezone'], false);
                $verdict = $this->dispatcher->check($request);
                if (!$verdict->allowed) {
                    $this->deferOrSkip($ctx, $touch, $reminder, $verdict->reason, $verdict->retryAt);
                    continue;
                }
                $attemptId = $this->dispatcher->submit($request);
            } catch (VoiceNotReady) {
                $voiceDown = true;
                $touches->update((string) $touch['id'], ['next_try_at' => $this->clock->now()->modify('+15 minutes')->format('Y-m-d H:i:s')]);
                if ((string) ($reminder['attention'] ?? '') === '') {
                    $reminders->update((string) $reminder['id'], ['attention' => 'voice_not_ready', 'handled_at' => null]);
                }
                continue;
            } catch (OutreachRefused $e) {
                $this->deferOrSkip($ctx, $touch, $reminder, $e->reason, $e->retryAt);
                continue;
            }
            $touches->update((string) $touch['id'], [
                'state' => 'calling',
                'attempts' => (int) $touch['attempts'] + 1,
                'last_attempt_id' => $attemptId,
            ]);
            if ((string) ($reminder['attention'] ?? '') === 'voice_not_ready') {
                $reminders->update((string) $reminder['id'], ['attention' => null]);
            }
            $queued++;
        }
        if ($voiceDown) {
            $this->alerts->voiceNotReady($ctx->tenantId());
        } elseif ($queued > 0) {
            $this->alerts->voiceRecovered($ctx->tenantId());
        }

        return $queued;
    }

    /**
     * @param array<string, mixed> $touch
     * @param array<string, mixed> $reminder
     */
    private function deferOrSkip(TenantContext $ctx, array $touch, array $reminder, string $reason, ?string $retryAt): void
    {
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        if ($retryAt !== null && $retryAt < (string) $reminder['due_at']) {
            $touches->update((string) $touch['id'], ['next_try_at' => $retryAt, 'skip_reason' => substr($reason, 0, 32)]);

            return;
        }
        $touches->update((string) $touch['id'], ['state' => 'skipped', 'skip_reason' => substr($reason, 0, 32)]);
        $reminders = $this->factory->tenant('captainremind_reminders', $ctx);
        if ($reason === 'suppressed') {
            $reminders->update((string) $reminder['id'], ['response' => 'opted_out', 'response_at' => $this->now()]);
        } elseif (in_array($reason, ['invalid_number', 'international'], true)) {
            $reminders->update((string) $reminder['id'], ['attention' => 'check_number', 'handled_at' => null]);
        }
    }

    /** Create the next occurrence of finished recurring reminders. */
    private function spawnRecurring(TenantContext $ctx): int
    {
        $reminders = $this->factory->tenant('captainremind_reminders', $ctx);
        $candidates = $reminders->filter([['next_spawned', '=', 0], ['due_at', '<', $this->now()]], 'due_at', 'ASC', 200);
        $made = 0;
        foreach ($candidates as $r) {
            $rule = json_decode((string) ($r['recurrence'] ?? 'null'), true);
            if (!is_array($rule)) {
                continue;
            }
            $reminders->update((string) $r['id'], ['next_spawned' => 1]);
            $next = self::nextOccurrence((string) $r['due_at'], (string) $r['timezone'], $rule, $this->clock->now());
            if ($next === null) {
                continue;
            }
            $seriesId = (string) (($r['series_id'] ?? '') ?: $r['id']);
            if (!empty($rule['count']) && $reminders->count([['series_id', '=', $seriesId]]) + 1 >= (int) $rule['count']) {
                continue;
            }
            $base = explode('@', (string) $r['external_id'])[0];
            $local = $next->setTimezone(new DateTimeZone((string) $r['timezone']));
            $externalId = mb_substr($base, 0, 110) . '@' . $local->format('Ymd-Hi');
            if ($reminders->where(['source' => (string) $r['source'], 'external_id' => $externalId]) !== []) {
                continue;
            }
            $copy = $r;
            unset($copy['id'], $copy['created_at'], $copy['updated_at'], $copy['tenant_id']);
            $id = $reminders->insert(array_merge($copy, [
                'external_id' => $externalId,
                'due_at' => $next->format('Y-m-d H:i:s'),
                'response' => null,
                'response_at' => null,
                'outcome' => null,
                'outcome_at' => null,
                'outcome_by' => null,
                'attention' => null,
                'handled_at' => null,
                'notes' => null,
                'series_id' => $seriesId,
                'next_spawned' => 0,
                'id' => Ulid::generate(),
            ]));
            $this->planner->replan($ctx, $id);
            $made++;
        }

        return $made;
    }

    /**
     * @param array<string, mixed> $rule {freq, interval, until?, count?}
     */
    public static function nextOccurrence(string $dueUtc, string $timezone, array $rule, DateTimeImmutable $nowUtc): ?DateTimeImmutable
    {
        try {
            $tz = new DateTimeZone($timezone);
        } catch (\Throwable) {
            $tz = new DateTimeZone('UTC');
        }
        $interval = max(1, (int) ($rule['interval'] ?? 1));
        $local = (new DateTimeImmutable($dueUtc . ' UTC'))->setTimezone($tz);
        $until = (string) ($rule['until'] ?? '');
        for ($guard = 0; $guard < 400; $guard++) {
            $local = match ((string) ($rule['freq'] ?? '')) {
                'daily' => $local->modify('+' . $interval . ' day'),
                'weekdays' => (int) $local->format('N') >= 5 ? $local->modify('+' . (8 - (int) $local->format('N')) . ' days') : $local->modify('+1 day'),
                'weekly' => $local->modify('+' . (7 * $interval) . ' days'),
                'monthly' => $local->modify('+' . $interval . ' month'),
                default => null,
            };
            if ($local === null) {
                return null;
            }
            if ($until !== '' && $local->format('Y-m-d') > $until) {
                return null;
            }
            $utc = $local->setTimezone(new DateTimeZone('UTC'));
            if ($utc > $nowUtc) {
                return $utc;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function safeType(TenantContext $ctx, string $id): ?array
    {
        try {
            return $this->types->get($ctx, $id);
        } catch (\Throwable) {
            return null;
        }
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
