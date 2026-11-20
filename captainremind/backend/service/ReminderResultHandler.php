<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\CaptainRemind\Engine\OutreachRefused;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\AttemptResult;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\CallRequest;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachResultSink;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What a finished call means for the reminder: record the reply, retry when nobody answered,
 * raise the item on the worklist, alert staff and escalate when the type asks for it.
 */
final class ReminderResultHandler implements OutreachResultSink
{
    /** Results that are worth another try later. */
    public const RETRY = ['no_answer', 'busy', 'failed', 'lost', 'machine'];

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

    public function attemptFinished(AttemptResult $result): void
    {
        if (!str_starts_with($result->tag, 'remind:')) {
            return;
        }
        $ctx = TenantContext::forTenant($result->tenantId);
        $touches = $this->factory->tenant('captainremind_touches', $ctx);
        $touch = $touches->find(substr($result->tag, 7));
        if ($touch === null) {
            return;
        }
        $reminders = $this->factory->tenant('captainremind_reminders', $ctx);
        $reminder = $reminders->find((string) $touch['reminder_id']);
        if ($reminder === null) {
            return;
        }
        try {
            $type = $this->types->get($ctx, (string) $reminder['type_id']);
        } catch (\Throwable) {
            $touches->update((string) $touch['id'], ['state' => 'done', 'result' => $result->result]);

            return;
        }
        $settings = $this->settings->get($ctx);
        $now = $this->now();
        $r = $result->result;
        $keyConf = null;
        foreach ($type['keys'] as $k) {
            if ((string) $k['response'] === $r && $r !== '') {
                $keyConf = $k;
            }
        }

        if ($keyConf !== null || $r === 'suppressed' || $r === 'wrong_person') {
            $response = $r === 'suppressed' ? 'opted_out' : $r;
            $attention = $keyConf['attention'] ?? ($r === 'wrong_person' ? 'check_number' : null);
            $patch = ['response' => $response, 'response_at' => $now];
            if ($attention !== null) {
                $patch['attention'] = $attention;
                $patch['handled_at'] = null;
            }
            $reminders->update((string) $reminder['id'], $patch);
            $touches->update((string) $touch['id'], ['state' => 'done', 'result' => $r]);
            if (in_array($response, TouchPlanner::CLOSED, true) || !empty($type['rules']['stop_when_confirmed'])) {
                $this->planner->cancelPending($ctx, (string) $reminder['id'], $response === 'opted_out' ? 'opted_out' : 'answered');
            }
            if ($attention !== null && ($attention === 'needs_help' || in_array($attention, $type['rules']['alert_on'] ?? [], true))) {
                $this->alerts->send($settings, $reminder, $type, $attention, $this->localDue($reminder), $ctx->tenantId());
            }
            if ($attention === 'needs_help' && !empty($type['rules']['escalation']['on_help'])) {
                $this->escalate($ctx, $settings, $reminder, $type, 'needs_help');
            }

            return;
        }

        if (in_array($r, self::RETRY, true)) {
            $attempts = (int) $touch['attempts'];
            $max = 1 + (int) ($type['rules']['retries'] ?? 2);
            $nextTry = $this->clock->now()->modify('+' . (int) ($type['rules']['retry_minutes'] ?? 60) . ' minutes');
            $due = new DateTimeImmutable((string) $reminder['due_at'] . ' UTC');
            $stillUseful = $nextTry < $due || (int) ($type['schedule'][0]['offset_minutes'] ?? -1) >= 0;
            if ($attempts < $max && $stillUseful) {
                $phones = json_decode((string) ($reminder['phones'] ?? '[]'), true);
                $count = is_array($phones) && $phones !== [] ? count($phones) : 1;
                $touches->update((string) $touch['id'], [
                    'state' => 'planned',
                    'next_try_at' => $nextTry->format('Y-m-d H:i:s'),
                    'phone_index' => $attempts % $count,
                    'result' => $r,
                ]);

                return;
            }
            $touches->update((string) $touch['id'], ['state' => 'done', 'result' => $r]);
            $this->maybeUnreachable($ctx, $settings, $reminder, $type);

            return;
        }

        // Answered without a key, or a message left on a machine: delivered, nothing more to do.
        $touches->update((string) $touch['id'], ['state' => 'done', 'result' => $r]);
        if ((string) ($reminder['response'] ?? '') === '') {
            $reminders->update((string) $reminder['id'], [
                'response' => $r === 'machine_message' ? 'message_left' : 'no_response',
                'response_at' => $now,
            ]);
        }
    }

    /**
     * After the last planned call failed: flag the reminder and escalate if the type says so.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $reminder
     * @param array<string, mixed> $type
     */
    private function maybeUnreachable(TenantContext $ctx, array $settings, array $reminder, array $type): void
    {
        $pending = $this->factory->tenant('captainremind_touches', $ctx)->filter([
            ['reminder_id', '=', (string) $reminder['id']],
            ['state', 'IN', ['planned', 'calling']],
        ]);
        if ($pending !== [] || (string) ($reminder['response'] ?? '') !== '') {
            return;
        }
        $this->factory->tenant('captainremind_reminders', $ctx)->update((string) $reminder['id'], [
            'response' => 'unreachable',
            'response_at' => $this->now(),
            'attention' => 'unreachable',
            'handled_at' => null,
        ]);
        if (!empty($type['rules']['escalation']['on_unreachable'])) {
            $this->escalate($ctx, $settings, $reminder, $type, 'unreachable');
        } elseif (in_array('unreachable', $type['rules']['alert_on'] ?? [], true)) {
            $this->alerts->send($settings, $reminder, $type, 'unreachable', $this->localDue($reminder), $ctx->tenantId());
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $reminder
     * @param array<string, mixed> $type
     */
    private function escalate(TenantContext $ctx, array $settings, array $reminder, array $type, string $why): void
    {
        $esc = $type['rules']['escalation'] ?? [];
        if (!empty($esc['email'])) {
            $this->alerts->send($settings, $reminder, $type, $why, $this->localDue($reminder), $ctx->tenantId());
        }
        $contact = (string) ($reminder['escalation_phone'] ?? '');
        if (empty($esc['call_contact']) || $contact === '') {
            return;
        }
        $name = (string) $reminder['contact_name'];
        $message = $why === 'needs_help'
            ? 'This is {business_name}. {name} asked for help during their check-in call. Please check on them as soon as you can.'
            : 'This is {business_name}. We could not reach {name} for their check-in call. Please check on them as soon as you can.';
        $escType = [
            'id' => (string) $type['id'],
            'language' => $type['language'],
            'voice' => $type['voice'],
            'caller_id' => $type['caller_id'],
            'script' => ['message' => $message, 'machine' => $message, 'no_input' => '', 'identity' => ['mode' => 'none']],
            'keys' => [
                ['key' => '1', 'label' => 'Acknowledged', 'prompt' => 'To let us know you got this message, press 1.', 'action' => 'result', 'response' => 'acknowledged', 'reply' => 'Thank you. Goodbye.'],
                ['key' => '9', 'label' => 'Repeat', 'prompt' => 'To hear it again, press 9.', 'action' => 'repeat', 'response' => ''],
            ],
            'rules' => ['amd' => 'leave', 'ring_seconds' => 40, 'window_days' => [1, 2, 3, 4, 5, 6, 7], 'window_start' => '00:00', 'window_end' => '23:59'],
        ];
        try {
            $values = $this->scripts->values($settings, $name, (string) $reminder['due_at'], (string) $reminder['timezone'], (string) $type['language'], []);
            $request = $this->scripts->request($ctx, $escType, $settings, $values, 'remind-esc:' . $reminder['id'], $contact, 'pstn', (string) $reminder['timezone'], false);
            // Urgent: ignore the reminder calling window and the daily cap, keep everything else.
            $request = new CallRequest(
                tenantId: $request->tenantId,
                tag: $request->tag,
                number: $request->number,
                dialKind: 'pstn',
                callerId: $request->callerId,
                callerName: $request->callerName,
                language: $request->language,
                main: $request->main,
                menu: $request->menu,
                keys: $request->keys,
                noInput: $request->noInput,
                gate: null,
                machine: $request->machine,
                isTest: false,
                window: null,
                dailyCap: 0,
                allowInternational: $request->allowInternational,
                homeCountryCode: $request->homeCountryCode,
                ringSeconds: 40,
            );
            $this->dispatcher->submit($request);
        } catch (VoiceNotReady|OutreachRefused) {
            $this->alerts->send($settings, $reminder, $type, $why, $this->localDue($reminder), $ctx->tenantId());
        }
    }

    /** @param array<string, mixed> $reminder */
    private function localDue(array $reminder): string
    {
        try {
            return (new DateTimeImmutable((string) $reminder['due_at'] . ' UTC'))
                ->setTimezone(new DateTimeZone((string) $reminder['timezone']))
                ->format('D j M Y, H:i');
        } catch (\Throwable) {
            return (string) $reminder['due_at'] . ' UTC';
        }
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
