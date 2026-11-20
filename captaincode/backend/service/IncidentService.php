<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\Modules\CaptainCode\Config\CodeDialplan;

/**
 * Incidents: created from the phone system's activation event (or replayed from its journal), then
 * kept up to date from target and response events. Every change adds to a permanent timeline;
 * incidents are never deleted.
 *
 * Responses from every channel (desk phone, mobile, admin portal, user portal, API, later app/SMS) go
 * through recordResponse(): one place, idempotent by source_ref, latest answer wins per person.
 */
final class IncidentService
{
    public const STATUSES = ['active', 'acknowledged', 'resolved', 'false_alarm', 'cancelled'];
    public const OPEN = ['active', 'acknowledged'];
    public const RESPONSE_KINDS = ['responding', 'cannot', 'acknowledged', 'none'];
    public const CHANNELS = ['desk_phone', 'mobile_call', 'admin_portal', 'user_portal', 'api', 'app', 'sms'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly Clock $clock,
        private readonly CodeService $codes,
        private readonly CodeDialplan $dialplan,
        private readonly CodeSettings $settings,
        private readonly LocationService $locations,
        private readonly CodeTelephony $telephony,
        private readonly NotificationCenter $alerts,
        private readonly ExtensionLookup $extensions,
        private readonly LinkedUserDirectory $owners,
        private readonly CodeAccess $access,
        private readonly \CaptainPbx\CaptainCore\Presence\PortalSignal $signals,
    ) {
    }

    // ------------------------------------------------------------------ events from the phone system

    /** @param array<string, string> $p */
    public function onEvent(TenantContext $ctx, string $stage, array $p, string $ts): void
    {
        $at = $this->toUtc($ts);
        match ($stage) {
            'activated' => $this->activated($ctx, [
                'uid' => (string) ($p['uid'] ?? ''),
                'code' => (string) ($p['code'] ?? ''),
                'ext' => (string) ($p['ext'] ?? ''),
                'loc' => (string) ($p['loc'] ?? ''),
                'method' => (string) ($p['method'] ?? 'phone'),
                'user' => (string) ($p['user'] ?? ''),
                'test' => (string) ($p['test'] ?? '0') === '1',
                'join' => (string) ($p['join'] ?? ''),
            ], $at, false),
            'refused', 'cancelled', 'location_invalid' => $this->attempt($ctx, $stage, $p, $at),
            'target' => $this->target($ctx, $p, $at),
            'answered' => $this->answered($ctx, $p, $at),
            'response' => $this->phoneResponse($ctx, $p, $at),
            'announced', 'allclear_played' => $this->announced($ctx, $stage, $p, $at),
            default => null,
        };
    }

    /**
     * Creates the incident for an activation (idempotent by activation id). A repeat activation while
     * the code is active joins the existing incident when the code says so.
     *
     * @param array{uid: string, code: string, ext: string, loc: string, method: string, user: string, test: bool, join: string} $a
     */
    public function activated(TenantContext $ctx, array $a, string $at, bool $late): ?string
    {
        if (preg_match('/^[0-9]{6,40}$/', $a['uid']) !== 1) {
            return null;
        }
        $existing = $this->incidents($ctx)->where(['activation_uid' => $a['uid']])[0] ?? null;
        if ($existing !== null) {
            $this->telephony->forgetActivation($ctx, $a['uid']);

            return (string) $existing['id'];
        }
        if ($a['join'] !== '' && $a['join'] !== $a['uid']) {
            $open = $this->incidents($ctx)->where(['activation_uid' => $a['join']])[0] ?? null;
            if ($open !== null && in_array((string) $open['status'], self::OPEN, true)) {
                $this->incidents($ctx)->update((string) $open['id'], ['repeat_activations' => (int) $open['repeat_activations'] + 1]);
                $this->event($ctx, (string) $open['id'], 'repeat_activation', [
                    'extension' => $a['ext'], 'location' => $a['loc'], 'method' => $a['method'], 'activation_uid' => $a['uid'],
                ], $at, $a['user'] !== '' ? $a['user'] : null, $a['ext'] !== '' ? $a['ext'] : null);
                $this->telephony->forgetActivation($ctx, $a['uid']);
                $this->signal($ctx, (string) $open['id']);

                return (string) $open['id'];
            }
        }

        $code = $a['code'] !== '' ? $this->factory->tenant('captaincode_codes', $ctx)->find($a['code']) : null;
        $snapshot = $code === null ? ['name' => 'Unknown code', 'short_name' => '?', 'color' => 'gray', 'priority' => 'emergency'] : [
            'name' => (string) $code['name'],
            'short_name' => (string) $code['short_name'],
            'description' => (string) ($code['description'] ?? ''),
            'category' => (string) ($code['category'] ?? ''),
            'color' => (string) $code['color'],
            'priority' => (string) $code['priority'],
            'dial_number' => (string) $code['dial_number'],
            'message_text' => (string) ($code['message_text'] ?? ''),
        ];
        $loc = $a['loc'] !== '' ? $this->locations->byNumber($ctx, $a['loc']) : null;
        [$userId, $userName] = $this->callerIdentity($ctx, $a['ext'], $a['user']);

        $id = null;
        for ($try = 0; $try < 5 && $id === null; ++$try) {
            try {
                $id = $this->connection->transactional(function () use ($ctx, $a, $at, $late, $code, $snapshot, $loc, $userId, $userName): string {
                    $id = $this->incidents($ctx)->insert([
                        'incident_number' => $this->nextNumber($ctx),
                        'activation_uid' => $a['uid'],
                        'code_id' => $code !== null ? (string) $code['id'] : null,
                        'code_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                        'priority' => (string) $snapshot['priority'],
                        'location_number' => $a['loc'] !== '' ? substr($a['loc'], 0, 8) : null,
                        'location_name' => $loc['name'] ?? ($a['loc'] !== '' ? 'Location ' . $a['loc'] . ' (not in the list)' : null),
                        'department' => ($loc['department'] ?? '') !== '' ? $loc['department'] : null,
                        'status' => 'active',
                        'trigger_method' => in_array($a['method'], ['phone', 'web', 'api', 'portal'], true) ? $a['method'] : 'phone',
                        'trigger_extension' => $a['ext'] !== '' ? substr($a['ext'], 0, 32) : null,
                        'trigger_user_id' => $userId,
                        'trigger_user' => $userName,
                        'activated_at' => $at,
                        'is_test' => $a['test'] ? 1 : 0,
                        'recorded_late' => $late ? 1 : 0,
                        'repeat_activations' => 0,
                        'open_warned' => 0,
                    ]);
                    $this->event($ctx, $id, 'activated', [
                        'method' => $a['method'], 'extension' => $a['ext'], 'location' => $a['loc'], 'test' => $a['test'], 'late' => $late,
                    ], $at, $userName, $a['ext'] !== '' ? $a['ext'] : null);
                    if ($a['loc'] !== '') {
                        $this->event($ctx, $id, 'location_received', ['number' => $a['loc'], 'name' => $loc['name'] ?? null, 'known' => $loc !== null], $at);
                    }
                    if ($code !== null) {
                        $this->createActions($ctx, $id, $code, $a['test'], $at);
                    }

                    return $id;
                });
            } catch (\Throwable $e) {
                if ($try === 4) {
                    throw $e;
                }
                usleep(50000);
            }
        }
        $this->telephony->forgetActivation($ctx, $a['uid']);
        $this->alertNew($ctx, (string) $id);
        $this->signal($ctx, (string) $id);

        return $id;
    }

    /** @param array<string, string> $p */
    private function attempt(TenantContext $ctx, string $stage, array $p, string $at): void
    {
        $this->event($ctx, null, 'attempt_' . $stage, [
            'code_id' => (string) ($p['code'] ?? ''),
            'extension' => (string) ($p['ext'] ?? ''),
            'reason' => (string) ($p['reason'] ?? ''),
            'location' => (string) ($p['loc'] ?? ''),
            'activation_uid' => (string) ($p['uid'] ?? ''),
        ], $at, null, ($p['ext'] ?? '') !== '' ? (string) $p['ext'] : null);
    }

    /** @param array<string, string> $p */
    private function target(TenantContext $ctx, array $p, string $at): void
    {
        $incident = $this->byUid($ctx, (string) ($p['uid'] ?? ''));
        $ref = (string) ($p['ref'] ?? '');
        if ($incident === null || preg_match('/^([pc][0-9]{1,3}|test)$/', $ref) !== 1) {
            return;
        }
        $action = $this->action($ctx, $incident, $ref, $at);
        $state = (string) ($p['state'] ?? '');
        $rows = $this->factory->tenant('captaincode_incident_actions', $ctx);
        $done = in_array((string) $action['status'], ['answered', 'responded'], true);
        $kindLabel = str_starts_with($ref, 'p') ? 'page' : 'call';
        switch ($state) {
            case 'started':
                $rows->update((string) $action['id'], ['status' => $done ? $action['status'] : 'started', 'started_at' => $action['started_at'] ?? $at]);
                $this->event($ctx, (string) $incident['id'], $kindLabel === 'page' ? 'page_started' : 'call_started', ['ref' => $ref, 'target' => $action['target_snapshot']['name'] ?? ''], $at);
                break;
            case 'attempt':
                $status = (string) ($p['status'] ?? '');
                $rows->update((string) $action['id'], ['attempts' => (int) $action['attempts'] + 1, 'error' => $status !== 'ANSWER' && !$done ? $this->dialError($status) : $action['error']]);
                if ($status !== 'ANSWER') {
                    $this->event($ctx, (string) $incident['id'], 'call_attempt', ['ref' => $ref, 'target' => $action['target_snapshot']['name'] ?? '', 'result' => $this->dialError($status), 'try' => (int) ($p['try'] ?? 0)], $at);
                }
                break;
            case 'unanswered':
                if (!$done) {
                    $rows->update((string) $action['id'], ['status' => 'unanswered', 'ended_at' => $at]);
                    $this->event($ctx, (string) $incident['id'], 'call_unanswered', ['ref' => $ref, 'target' => $action['target_snapshot']['name'] ?? ''], $at);
                    $this->alertProblem($ctx, $incident, 'Nobody answered ' . ($action['target_snapshot']['name'] ?? 'a call-out'));
                }
                break;
            case 'stopped':
                if (!$done) {
                    $rows->update((string) $action['id'], ['status' => 'stopped', 'ended_at' => $at]);
                }
                break;
            case 'ended':
                $cause = (int) ($p['cause'] ?? 0);
                $fresh = $rows->find((string) $action['id']) ?? $action;
                if (str_starts_with($ref, 'p')) {
                    $ok = in_array($cause, [0, 16, 31], true);
                    $rows->update((string) $action['id'], ['status' => $ok ? 'ended' : 'failed', 'ended_at' => $at, 'error' => $ok ? null : 'Page group did not answer (cause ' . $cause . ')']);
                    $this->event($ctx, (string) $incident['id'], $ok ? 'page_ended' : 'page_failed', ['ref' => $ref, 'target' => $action['target_snapshot']['name'] ?? '', 'cause' => $cause], $at);
                    if (!$ok) {
                        $this->alertProblem($ctx, $incident, 'Overhead page failed: ' . ($action['target_snapshot']['name'] ?? ''));
                    }
                } elseif ((string) $fresh['ended_at'] === '' || $fresh['ended_at'] === null) {
                    $rows->update((string) $action['id'], ['ended_at' => $at]);
                }
                break;
        }
    }

    /** @param array<string, string> $p */
    private function answered(TenantContext $ctx, array $p, string $at): void
    {
        $incident = $this->byUid($ctx, (string) ($p['uid'] ?? ''));
        if ($incident === null) {
            return;
        }
        $ref = (string) ($p['ref'] ?? '');
        $action = $this->action($ctx, $incident, $ref, $at);
        $who = $this->who($ctx, $action, (string) ($p['who'] ?? ''));
        $this->factory->tenant('captaincode_incident_actions', $ctx)->update((string) $action['id'], [
            'status' => (string) $action['status'] === 'responded' ? 'responded' : 'answered',
            'connected_at' => $action['connected_at'] ?? $at,
            'answered_by' => $who,
        ]);
        $this->event($ctx, (string) $incident['id'], 'call_answered', ['ref' => $ref, 'target' => $action['target_snapshot']['name'] ?? '', 'by' => $who], $at);
    }

    /** @param array<string, string> $p */
    private function phoneResponse(TenantContext $ctx, array $p, string $at): void
    {
        $incident = $this->byUid($ctx, (string) ($p['uid'] ?? ''));
        $rid = (string) ($p['rid'] ?? '');
        if ($incident === null || $rid === '') {
            return;
        }
        $ref = (string) ($p['ref'] ?? '');
        $action = $this->action($ctx, $incident, $ref, $at);
        $who = $this->who($ctx, $action, (string) ($p['who'] ?? ''));
        $kind = (string) ($p['kind'] ?? 'none');
        $this->recordResponse($ctx, (string) $incident['id'], [
            'kind' => in_array($kind, self::RESPONSE_KINDS, true) ? $kind : 'none',
            'channel' => ($action['target_snapshot']['kind'] ?? '') === 'phone' ? 'mobile_call' : 'desk_phone',
            'extension' => ($action['target_snapshot']['kind'] ?? '') === 'phone' ? null : $who,
            'phone_number' => ($action['target_snapshot']['kind'] ?? '') === 'phone' ? $who : null,
            'label' => (string) ($action['target_snapshot']['label'] ?? $action['target_snapshot']['name'] ?? ''),
            'source_ref' => 'phone:' . $rid,
            'action_id' => (string) $action['id'],
        ], $at);
        $this->telephony->forgetResponse($ctx, $rid);
    }

    /** @param array<string, string> $p */
    private function announced(TenantContext $ctx, string $stage, array $p, string $at): void
    {
        $incident = $this->byUid($ctx, (string) ($p['uid'] ?? ''));
        if ($incident === null) {
            return;
        }
        $this->event($ctx, (string) $incident['id'], $stage === 'announced' ? 'announcement_played' : 'allclear_played', ['count' => (int) ($p['count'] ?? 1)], $at);
    }

    // ------------------------------------------------------------------ responses (every channel)

    /**
     * @param array{kind: string, channel: string, user_id?: ?string, extension?: ?string, phone_number?: ?string,
     *              label?: ?string, source_ref: string, action_id?: ?string} $r
     * @return array<string, mixed>|null the stored response, or null when it was a duplicate
     */
    public function recordResponse(TenantContext $ctx, string $incidentId, array $r, ?string $at = null): ?array
    {
        $at ??= $this->now();
        $incident = $this->incidents($ctx)->find($incidentId);
        if ($incident === null) {
            throw new NotFoundException('Incident not found');
        }
        if (!in_array($r['kind'], self::RESPONSE_KINDS, true) || !in_array($r['channel'], self::CHANNELS, true)) {
            throw new ValidationException(['kind' => ['Unknown response.']]);
        }
        $rows = $this->factory->tenant('captaincode_incident_responses', $ctx);
        $ref = substr($r['source_ref'], 0, 128);
        if ($rows->where(['source_ref' => $ref]) !== []) {
            return null;
        }
        $late = !in_array((string) $incident['status'], self::OPEN, true);
        $data = [
            'incident_id' => $incidentId,
            'action_id' => $r['action_id'] ?? null,
            'kind' => $r['kind'],
            'channel' => $r['channel'],
            'user_id' => $r['user_id'] ?? null,
            'extension' => isset($r['extension']) && $r['extension'] !== '' ? substr((string) $r['extension'], 0, 32) : null,
            'phone_number' => isset($r['phone_number']) && $r['phone_number'] !== '' ? substr((string) $r['phone_number'], 0, 32) : null,
            'label' => isset($r['label']) && $r['label'] !== '' ? mb_substr((string) $r['label'], 0, 190) : null,
            'at' => $at,
            'source_ref' => $ref,
            'late' => $late ? 1 : 0,
        ];
        try {
            $id = $rows->insert($data);
        } catch (\Throwable) {
            return null; // same source_ref stored at the same moment by another worker
        }
        if (($r['action_id'] ?? null) !== null && $r['kind'] !== 'none') {
            $this->factory->tenant('captaincode_incident_actions', $ctx)->update((string) $r['action_id'], ['status' => 'responded']);
        }
        $this->event($ctx, $incidentId, 'response', [
            'kind' => $r['kind'], 'channel' => $r['channel'], 'who' => $data['label'] ?? $data['extension'] ?? $data['phone_number'] ?? '', 'late' => $late,
        ], $at, $data['label'], $data['extension']);
        if (!$late && in_array($r['kind'], ['responding', 'acknowledged'], true)) {
            $patch = [];
            if ($incident['first_response_at'] === null) {
                $patch['first_response_at'] = $at;
            }
            if ((string) $incident['status'] === 'active') {
                $patch['status'] = 'acknowledged';
                $patch['acknowledged_at'] = $at;
                $patch['acknowledged_by'] = $data['label'] ?? $data['extension'] ?? $data['phone_number'];
            }
            if ($patch !== []) {
                $this->incidents($ctx)->update($incidentId, $patch);
            }
        }
        $this->signal($ctx, $incidentId);

        return $rows->find($id);
    }

    // ------------------------------------------------------------------ lifecycle from the web

    /** @return array<string, mixed> */
    public function activateFromWeb(TenantContext $ctx, string $codeId, string $location, string $who, bool $test, string $method): array
    {
        $code = $this->codes->row($ctx, $codeId);
        if (!(bool) $code['enabled']) {
            throw new ConflictException('This emergency code is turned off.');
        }
        $location = trim($location);
        if ($location !== '' && preg_match('/^[0-9]{1,8}$/', $location) !== 1) {
            throw new ValidationException(['location' => ['Use the location number (digits only).']]);
        }
        if ((string) $code['ask_location'] === 'required' && $location === '') {
            throw new ValidationException(['location' => ['This code needs a location.']]);
        }
        $uid = CodeTelephony::newUid();
        $test = $test || !(bool) $code['live'];
        if ($test && (string) ($this->settings->get($ctx)['test_extension'] ?? '') === '') {
            throw new ValidationException(['test' => ['Set a test phone in Settings first.']]);
        }
        $sent = $this->telephony->activate($ctx, $codeId, $uid, $location, $who, $test, $method);
        if (!$sent) {
            throw new ConflictException('The phone system did not accept the activation. Dial the code from a phone.');
        }
        // The phone system reports the activation in about a second; create the record now so the
        // screen shows it at once (the event finds it by activation id and does not create another).
        $id = $this->activated($ctx, [
            'uid' => $uid, 'code' => $codeId, 'ext' => '', 'loc' => $location, 'method' => $method,
            'user' => $who, 'test' => $test, 'join' => '',
        ], $this->now(), false);

        return $this->detail($ctx, (string) $id);
    }

    /** @return array<string, mixed> */
    public function acknowledge(TenantContext $ctx, string $id, string $who, ?string $userId): array
    {
        $this->open($ctx, $id);
        $this->recordResponse($ctx, $id, [
            'kind' => 'acknowledged', 'channel' => 'admin_portal', 'user_id' => $userId, 'label' => $who,
            'source_ref' => 'web:ack:' . $id . ':' . ($userId ?? $who),
        ]);

        return $this->detail($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function respondFromWeb(TenantContext $ctx, string $id, string $kind, string $channel, string $who, ?string $userId, ?string $extension = null): array
    {
        if (!in_array($kind, ['responding', 'cannot'], true)) {
            throw new ValidationException(['kind' => ['Choose Responding or Cannot respond.']]);
        }
        $this->open($ctx, $id);
        $this->recordResponse($ctx, $id, [
            'kind' => $kind, 'channel' => $channel, 'user_id' => $userId, 'label' => $who, 'extension' => $extension,
            'source_ref' => $channel . ':' . $id . ':' . ($userId ?? $who) . ':' . bin2hex(random_bytes(4)),
        ]);

        return $this->detail($ctx, $id);
    }

    /** All clear (resolved) or false alarm. Stops repeats and retries; plays the all-clear if set. */
    public function close(TenantContext $ctx, string $id, string $status, string $notes, string $who): array
    {
        if (!in_array($status, ['resolved', 'false_alarm'], true)) {
            throw new ValidationException(['status' => ['Choose All clear or False alarm.']]);
        }
        $incident = $this->open($ctx, $id);
        $at = $this->now();
        $duration = max(0, strtotime($at) - strtotime((string) $incident['activated_at']));
        $this->incidents($ctx)->update($id, [
            'status' => $status,
            'resolved_by' => $who,
            'resolved_at' => $at,
            'resolution_notes' => mb_substr(trim($notes), 0, 4000) ?: null,
            'duration_seconds' => $duration,
        ]);
        $codeId = (string) ($incident['code_id'] ?? '');
        $uid = (string) $incident['activation_uid'];
        $this->telephony->stop($ctx, $codeId, $uid);
        $this->event($ctx, $id, $status === 'resolved' ? 'all_clear' : 'false_alarm', ['notes' => trim($notes)], $at, $who);
        $played = false;
        if ($codeId !== '' && !(bool) $incident['is_test']) {
            $code = $this->factory->tenant('captaincode_codes', $ctx)->find($codeId);
            if ($code !== null && (bool) $code['allclear_enabled']) {
                $played = $this->telephony->allClear($ctx, $codeId, $uid, (string) ($incident['location_number'] ?? ''));
                $this->event($ctx, $id, $played ? 'allclear_started' : 'allclear_failed', [], $at);
            }
        }
        $this->signal($ctx, $id);
        $this->alerts->publish(
            title: ($status === 'resolved' ? 'All clear: ' : 'False alarm: ') . $this->title($incident),
            body: 'Closed by ' . $who . '.',
            severity: NotificationSeverity::Info,
            category: 'captaincode',
            subjectTenantId: (string) $ctx->tenantId(),
            sourceModule: 'captaincode',
            dedupeKey: 'captaincode:incident:' . $id,
            meta: ['href' => '/captain-code'],
        );

        return $this->detail($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function addNote(TenantContext $ctx, string $id, string $note, string $who): array
    {
        $note = mb_substr(trim($note), 0, 2000);
        if ($note === '') {
            throw new ValidationException(['note' => ['Write the note first.']]);
        }
        $this->get($ctx, $id);
        $this->event($ctx, $id, 'note', ['text' => $note], $this->now(), $who);
        $this->signal($ctx, $id);

        return $this->detail($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function setLocation(TenantContext $ctx, string $id, string $number, string $who): array
    {
        $incident = $this->open($ctx, $id);
        $number = trim($number);
        if (preg_match('/^[0-9]{1,8}$/', $number) !== 1) {
            throw new ValidationException(['location' => ['Use the location number (digits only).']]);
        }
        $loc = $this->locations->byNumber($ctx, $number);
        $this->incidents($ctx)->update($id, [
            'location_number' => $number,
            'location_name' => $loc['name'] ?? 'Location ' . $number . ' (not in the list)',
            'department' => ($loc['department'] ?? '') !== '' ? $loc['department'] : null,
        ]);
        $this->signal($ctx, $id);
        $this->event($ctx, $id, 'location_changed', ['from' => (string) ($incident['location_number'] ?? ''), 'to' => $number, 'name' => $loc['name'] ?? null], $this->now(), $who);

        return $this->detail($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function repeat(TenantContext $ctx, string $id, string $who): array
    {
        $incident = $this->open($ctx, $id);
        if ((string) ($incident['code_id'] ?? '') === '') {
            throw new ConflictException('The code of this incident no longer exists.');
        }
        $ok = $this->telephony->repeat($ctx, (string) $incident['code_id'], (string) $incident['activation_uid'], (string) ($incident['location_number'] ?? ''));
        $this->event($ctx, $id, $ok ? 'repeat_requested' : 'repeat_failed', [], $this->now(), $who);
        if (!$ok) {
            throw new ConflictException('The phone system did not accept the request.');
        }

        return $this->detail($ctx, $id);
    }

    /** @return array<string, mixed> */
    public function retry(TenantContext $ctx, string $id, string $actionId, string $who): array
    {
        $incident = $this->open($ctx, $id);
        $action = $this->factory->tenant('captaincode_incident_actions', $ctx)->find($actionId);
        $action = $action !== null ? self::decodeAction($action) : null;
        if ($action === null || (string) $action['incident_id'] !== $id) {
            throw new NotFoundException('Action not found');
        }
        if (!in_array((string) $action['status'], ['failed', 'unanswered', 'stopped', 'pending'], true)) {
            throw new ConflictException('Only failed or unanswered alerts can be retried.');
        }
        $ok = $this->telephony->retry($ctx, (string) $incident['code_id'], (string) $incident['activation_uid'], (string) ($incident['location_number'] ?? ''), (string) $action['target_ref']);
        if (!$ok) {
            throw new ConflictException('The phone system did not accept the retry.');
        }
        $this->factory->tenant('captaincode_incident_actions', $ctx)->update($actionId, ['retry_count' => (int) $action['retry_count'] + 1, 'status' => 'started', 'error' => null]);
        $this->event($ctx, $id, 'retry_requested', ['ref' => (string) $action['target_ref'], 'target' => $action['target_snapshot']['name'] ?? ''], $this->now(), $who);

        return $this->detail($ctx, $id);
    }

    // ------------------------------------------------------------------ reading

    /**
     * @param array<string, mixed> $f
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(TenantContext $ctx, array $f, int $page = 1, int $perPage = 25): array
    {
        [$where, $params] = $this->filterSql($ctx, $f);
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        $total = (int) ($this->connection->selectOne('SELECT COUNT(*) AS c FROM captaincode_incidents i WHERE ' . $where, $params)['c'] ?? 0);
        $rows = $this->connection->select(
            'SELECT i.* FROM captaincode_incidents i WHERE ' . $where . ' ORDER BY i.activated_at DESC, i.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $params,
        );

        return ['rows' => array_map(fn (array $r): array => $this->presentRow($ctx, $r), $rows), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @param array<string, mixed> $f
     * @return array{0: string, 1: list<mixed>}
     */
    public function filterSql(TenantContext $ctx, array $f): array
    {
        $where = ['i.tenant_id = ?'];
        $params = [(string) $ctx->tenantId()];
        if (($f['status'] ?? '') === 'open') {
            $where[] = "i.status IN ('active','acknowledged')";
        } elseif (in_array($f['status'] ?? '', self::STATUSES, true)) {
            $where[] = 'i.status = ?';
            $params[] = (string) $f['status'];
        }
        foreach (['code_id' => 'i.code_id', 'extension' => 'i.trigger_extension', 'location' => 'i.location_number', 'method' => 'i.trigger_method', 'priority' => 'i.priority'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $where[] = $col . ' = ?';
                $params[] = (string) $f[$k];
            }
        }
        if (($f['department'] ?? '') !== '') {
            $where[] = 'i.department = ?';
            $params[] = (string) $f['department'];
        }
        if (($f['user'] ?? '') !== '') {
            $where[] = 'i.trigger_user LIKE ?';
            $params[] = '%' . (string) $f['user'] . '%';
        }
        // Dates are whole days in the viewer's time zone (tz), stored times are UTC.
        $tz = self::zone((string) ($f['tz'] ?? ''));
        if (($f['from'] ?? '') !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr((string) $f['from'], 0, 10)) === 1) {
            $where[] = 'i.activated_at >= ?';
            $params[] = (new \DateTimeImmutable(substr((string) $f['from'], 0, 10) . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if (($f['to'] ?? '') !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr((string) $f['to'], 0, 10)) === 1) {
            $where[] = 'i.activated_at <= ?';
            $params[] = (new \DateTimeImmutable(substr((string) $f['to'], 0, 10) . ' 23:59:59', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if (($f['tests'] ?? '') !== '1') {
            $where[] = 'i.is_test = 0';
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = '(i.incident_number LIKE ? OR i.location_name LIKE ? OR i.trigger_extension LIKE ? OR i.trigger_user LIKE ?)';
            $q = '%' . (string) $f['q'] . '%';
            array_push($params, $q, $q, $q, $q);
        }

        return [implode(' AND ', $where), $params];
    }

    /** @return array<string, mixed> */
    public function detail(TenantContext $ctx, string $id): array
    {
        $incident = $this->get($ctx, $id);
        $actions = [];
        foreach ($this->factory->tenant('captaincode_incident_actions', $ctx)->filter([['incident_id', '=', $id]], 'target_ref') as $a) {
            $actions[] = [
                'id' => (string) $a['id'],
                'ref' => (string) $a['target_ref'],
                'kind' => (string) $a['kind'],
                'target' => self::decodeAction($a)['target_snapshot'],
                'status' => (string) $a['status'],
                'attempts' => (int) $a['attempts'],
                'started_at' => $a['started_at'],
                'connected_at' => $a['connected_at'],
                'ended_at' => $a['ended_at'],
                'answered_by' => $a['answered_by'],
                'error' => $a['error'],
                'retry_count' => (int) $a['retry_count'],
            ];
        }
        $responses = [];
        foreach ($this->factory->tenant('captaincode_incident_responses', $ctx)->filter([['incident_id', '=', $id]], 'at') as $r) {
            $responses[] = [
                'id' => (string) $r['id'],
                'kind' => (string) $r['kind'],
                'channel' => (string) $r['channel'],
                'who' => (string) ($r['label'] ?? $r['extension'] ?? $r['phone_number'] ?? ''),
                'extension' => $r['extension'],
                'phone_number' => $r['phone_number'],
                'at' => (string) $r['at'],
                'late' => (bool) $r['late'],
            ];
        }
        $events = [];
        foreach ($this->connection->select(
            'SELECT * FROM captaincode_incident_events WHERE tenant_id = ? AND incident_id = ? ORDER BY at ASC, at_ms ASC, id ASC',
            [(string) $ctx->tenantId(), $id],
        ) as $e) {
            $events[] = [
                'at' => (string) $e['at'],
                'type' => (string) $e['type'],
                'actor' => (string) ($e['actor_user'] ?? ''),
                'extension' => (string) ($e['actor_extension'] ?? ''),
                'data' => is_string($e['data']) ? (json_decode($e['data'], true) ?: []) : ($e['data'] ?? []),
            ];
        }

        return ['incident' => $this->presentRow($ctx, $incident), 'actions' => $actions, 'responses' => $responses, 'timeline' => $events];
    }

    /** @return list<array<string, mixed>> */
    public function active(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->list($ctx, ['status' => 'open', 'tests' => '1'], 1, 100)['rows'] as $row) {
            $out[] = $this->detail($ctx, (string) $row['id']);
        }

        return $out;
    }

    /**
     * What a portal user sees now: the codes they may call and the open incidents that concern them
     * (alerted or managing). "alarm" is true only while it still needs them: alerted and not yet
     * answered, or managing and nobody has acknowledged yet. Nothing older than the current state is
     * ever returned, so a reconnecting portal never replays old alerts.
     *
     * @return array{can_call: list<array<string, mixed>>, incidents: list<array<string, mixed>>}
     */
    public function portalState(TenantContext $ctx, string $userId, bool $orgResponder): array
    {
        $canCall = [];
        foreach ($this->factory->tenant('captaincode_codes', $ctx, true)->filter([['enabled', '=', 1], ['live', '=', 1]], 'name') as $code) {
            if ($this->access->canCall($ctx, $code, $userId)) {
                $canCall[] = [
                    'id' => (string) $code['id'], 'name' => (string) $code['name'], 'short_name' => (string) $code['short_name'],
                    'color' => (string) $code['color'], 'priority' => (string) $code['priority'],
                    'dial_number' => (string) $code['dial_number'], 'ask_location' => (string) $code['ask_location'],
                ];
            }
        }
        $me = $this->access->me($ctx, $userId);
        $out = [];
        foreach ($this->incidents($ctx)->filter([['status', 'IN', self::OPEN]], 'activated_at', 'DESC', 50) as $row) {
            $code = ($row['code_id'] ?? null) !== null ? $this->factory->tenant('captaincode_codes', $ctx, true)->find((string) $row['code_id']) : null;
            $alerted = $code !== null && $this->access->isAlerted($ctx, $code, $userId);
            $manager = $orgResponder || ($code !== null && $this->access->isManager($ctx, $code, $userId));
            if (!$alerted && !$manager) {
                continue;
            }
            $mine = null;
            $latest = [];
            foreach ($this->factory->tenant('captaincode_incident_responses', $ctx)->filter([['incident_id', '=', (string) $row['id']], ['late', '=', 0]], 'at') as $r) {
                $kind = (string) $r['kind'];
                $who = (string) ($r['user_id'] ?? '') ?: (string) ($r['extension'] ?? '') ?: (string) ($r['phone_number'] ?? '') ?: (string) ($r['label'] ?? '');
                if ($kind !== 'none' && $kind !== 'acknowledged') {
                    $latest[$who] = $kind;
                }
                $isMe = ((string) ($r['user_id'] ?? '') === $userId)
                    || (($r['extension'] ?? null) !== null && in_array((string) $r['extension'], $me['numbers'], true));
                if ($isMe && $kind !== 'none') {
                    $mine = ['kind' => $kind, 'channel' => (string) $r['channel'], 'at' => (string) $r['at']];
                }
            }
            $counts = array_count_values($latest);
            $responding = (int) ($counts['responding'] ?? 0);
            $cannot = (int) ($counts['cannot'] ?? 0);
            $p = $this->presentRow($ctx, $row);
            $out[] = $p + [
                'my' => [
                    'alerted' => $alerted,
                    'manager' => $manager,
                    'answer' => $mine,
                    'alarm' => ($alerted && $mine === null) || ($manager && (string) $row['status'] === 'active'),
                ],
                'counts' => ['responding' => $responding, 'cannot' => $cannot],
            ];
        }

        return ['can_call' => $canCall, 'incidents' => $out];
    }

    /** Throws unless this portal user may manage (or, with $answer, answer) the incident. */
    public function assertPortalAccess(TenantContext $ctx, string $id, string $userId, bool $orgResponder, bool $answer): array
    {
        $row = $this->get($ctx, $id);
        $code = ($row['code_id'] ?? null) !== null ? $this->factory->tenant('captaincode_codes', $ctx, true)->find((string) $row['code_id']) : null;
        $manager = $orgResponder || ($code !== null && $this->access->isManager($ctx, $code, $userId));
        $alerted = $code !== null && $this->access->isAlerted($ctx, $code, $userId);
        if (!$manager && !($answer && $alerted)) {
            throw new \CaptainPbx\CaptainCore\Security\AccessDeniedException('This incident is not yours to change.');
        }

        return $row;
    }

    /** Tells the people concerned (alerted and managers) to re-read their portal state. */
    private function signal(TenantContext $ctx, string $incidentId): void
    {
        try {
            $row = $this->incidents($ctx)->find($incidentId);
            if ($row === null || ($row['code_id'] ?? null) === null) {
                return;
            }
            $this->signals->toUsers((string) $ctx->tenantId(), $this->access->recipients($ctx, (string) $row['code_id']), 'captaincode.changed', ['incident_id' => $incidentId]);
        } catch (\Throwable) {
            // Portal checks on its own too.
        }
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        $row = $this->incidents($ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Incident not found');
        }

        return $row;
    }

    // ------------------------------------------------------------------ background checks

    /**
     * Replays activations and key presses the phone system journaled but the event service did not
     * deliver (for example while it was down). Entries younger than $graceSeconds are left for the
     * normal event path.
     *
     * @return array{activations: int, responses: int}
     */
    public function replayJournal(TenantContext $ctx, int $graceSeconds = 20): array
    {
        $now = time();
        $acts = 0;
        foreach ($this->telephony->activationJournal($ctx) as $uid => $line) {
            $f = explode('|', (string) $line);
            $epoch = (int) ($f[3] ?? 0);
            if ($epoch > 0 && $now - $epoch < $graceSeconds) {
                continue;
            }
            $before = $this->byUid($ctx, (string) $uid);
            $this->activated($ctx, [
                'uid' => (string) $uid, 'code' => (string) ($f[0] ?? ''), 'ext' => (string) ($f[1] ?? ''), 'loc' => (string) ($f[2] ?? ''),
                'method' => (string) ($f[4] ?? 'phone'), 'test' => (string) ($f[5] ?? '0') === '1', 'user' => (string) ($f[6] ?? ''), 'join' => '',
            ], gmdate('Y-m-d H:i:s', $epoch > 0 ? $epoch : $now), true);
            if ($before === null) {
                ++$acts;
            }
            $this->telephony->forgetActivation($ctx, (string) $uid);
        }
        $resp = 0;
        foreach ($this->telephony->responseJournal($ctx) as $rid => $line) {
            $f = explode('|', (string) $line);
            $epoch = (int) ($f[4] ?? 0);
            if ($epoch > 0 && $now - $epoch < $graceSeconds) {
                continue;
            }
            $this->phoneResponse($ctx, ['uid' => (string) ($f[0] ?? ''), 'ref' => (string) ($f[1] ?? ''), 'kind' => (string) ($f[2] ?? 'none'), 'who' => (string) ($f[3] ?? ''), 'rid' => (string) $rid], gmdate('Y-m-d H:i:s', $epoch > 0 ? $epoch : $now));
            $this->telephony->forgetResponse($ctx, (string) $rid);
            ++$resp;
        }

        return ['activations' => $acts, 'responses' => $resp];
    }

    /** Warns once about incidents still open after the configured time. */
    public function warnLongOpen(TenantContext $ctx): int
    {
        $minutes = (int) $this->settings->get($ctx)['open_warning_minutes'];
        $before = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
        $n = 0;
        foreach ($this->incidents($ctx)->filter([['status', 'IN', self::OPEN], ['activated_at', '<', $before], ['open_warned', '=', 0]], 'activated_at') as $row) {
            $this->incidents($ctx)->update((string) $row['id'], ['open_warned' => 1]);
            $this->alerts->publish(
                title: 'Still open: ' . $this->title($row),
                body: 'Declare all clear or mark it a false alarm when it is over.',
                severity: NotificationSeverity::Warning,
                category: 'captaincode',
                subjectTenantId: (string) $ctx->tenantId(),
                sourceModule: 'captaincode',
                dedupeKey: 'captaincode:open:' . $row['id'],
                meta: ['href' => '/captain-code'],
            );
            ++$n;
        }

        return $n;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, mixed> */
    private function presentRow(TenantContext $ctx, array $r): array
    {
        $snap = is_string($r['code_snapshot']) ? (json_decode($r['code_snapshot'], true) ?: []) : (array) $r['code_snapshot'];
        $end = $r['resolved_at'] ?? null;
        $duration = $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : max(0, ($end !== null ? strtotime((string) $end) : time()) - strtotime((string) $r['activated_at'] . ' UTC'));

        return [
            'id' => (string) $r['id'],
            'number' => (string) $r['incident_number'],
            'code_id' => $r['code_id'] !== null ? (string) $r['code_id'] : null,
            'code' => $snap,
            'priority' => (string) $r['priority'],
            'location_number' => (string) ($r['location_number'] ?? ''),
            'location_name' => (string) ($r['location_name'] ?? ''),
            'department' => (string) ($r['department'] ?? ''),
            'status' => (string) $r['status'],
            'trigger_method' => (string) $r['trigger_method'],
            'trigger_extension' => (string) ($r['trigger_extension'] ?? ''),
            'trigger_user' => (string) ($r['trigger_user'] ?? ''),
            'activated_at' => (string) $r['activated_at'],
            'first_response_at' => $r['first_response_at'],
            'acknowledged_by' => $r['acknowledged_by'],
            'acknowledged_at' => $r['acknowledged_at'],
            'resolved_by' => $r['resolved_by'],
            'resolved_at' => $r['resolved_at'],
            'resolution_notes' => (string) ($r['resolution_notes'] ?? ''),
            'duration_seconds' => $duration,
            'repeat_activations' => (int) $r['repeat_activations'],
            'is_test' => (bool) $r['is_test'],
            'recorded_late' => (bool) $r['recorded_late'],
        ];
    }

    /** Creates one action row per target the dialplan will alert, with the same references. */
    private function createActions(TenantContext $ctx, string $incidentId, array $code, bool $test, string $at): void
    {
        $rows = $this->factory->tenant('captaincode_incident_actions', $ctx);
        if ($test) {
            $ext = (string) ($this->settings->get($ctx)['test_extension'] ?? '');
            $rows->insert(['incident_id' => $incidentId, 'kind' => 'extension', 'target_ref' => 'test', 'target_id' => null, 'target_snapshot' => json_encode(['kind' => 'extension', 'name' => 'Test phone ' . $ext, 'number' => $ext]), 'status' => 'pending', 'attempts' => 0, 'retry_count' => 0]);

            return;
        }
        $plan = $this->dialplan->plan($ctx, $code);
        foreach ([...$plan['pages'], ...$plan['callouts']] as $t) {
            $rows->insert([
                'incident_id' => $incidentId,
                'kind' => (string) $t['kind'],
                'target_ref' => (string) $t['ref'],
                'target_id' => $t['target_id'] ?? null,
                'target_snapshot' => json_encode(['kind' => (string) $t['kind'], 'name' => (string) $t['resolved']['name'], 'number' => (string) $t['resolved']['number'], 'label' => (string) ($t['label'] ?? '')], JSON_UNESCAPED_UNICODE),
                'status' => 'pending',
                'attempts' => 0,
                'retry_count' => 0,
            ]);
        }
    }

    /** The action for a reference, created if the dialplan reports one the incident did not expect. */
    private function action(TenantContext $ctx, array $incident, string $ref, string $at): array
    {
        $rows = $this->factory->tenant('captaincode_incident_actions', $ctx);
        $row = $rows->where(['incident_id' => (string) $incident['id'], 'target_ref' => $ref])[0] ?? null;
        if ($row !== null) {
            return self::decodeAction($row);
        }
        $id = $rows->insert([
            'incident_id' => (string) $incident['id'],
            'kind' => str_starts_with($ref, 'p') ? 'page' : 'call',
            'target_ref' => $ref,
            'target_snapshot' => json_encode(['kind' => str_starts_with($ref, 'p') ? 'page' : 'call', 'name' => 'Alert ' . $ref]),
            'status' => 'pending',
            'attempts' => 0,
            'retry_count' => 0,
        ]);

        return self::decodeAction((array) $rows->find($id));
    }

    /** @return array<string, mixed> */
    private static function decodeAction(array $row): array
    {
        if (is_string($row['target_snapshot'] ?? null)) {
            $row['target_snapshot'] = json_decode($row['target_snapshot'], true) ?: [];
        }

        return $row;
    }

    /**
     * Who answered. Extension and phone targets: the number that was called. Ring groups: the member's
     * extension when the phone system reports one that really is an extension here, else the group.
     */
    private function who(TenantContext $ctx, array $action, string $raw): string
    {
        $t = (array) ($action['target_snapshot'] ?? []);
        $kind = (string) ($t['kind'] ?? '');
        if (in_array($kind, ['extension', 'phone'], true) && (string) ($t['number'] ?? '') !== '') {
            return substr((string) $t['number'], 0, 32);
        }
        foreach (explode('/', $raw) as $n) {
            $n = trim($n);
            if ($n !== '' && $this->extensions->idByNumber((string) $ctx->tenantId(), $n) !== null) {
                return substr($n, 0, 32);
            }
        }

        return mb_substr('member of ' . (string) ($t['name'] ?? 'ring group'), 0, 32);
    }

    /** @return array{0: ?string, 1: ?string} */
    private function callerIdentity(TenantContext $ctx, string $ext, string $user): array
    {
        if ($user !== '') {
            return [null, $user];
        }
        if ($ext === '') {
            return [null, null];
        }
        try {
            $extId = $this->extensions->idByNumber((string) $ctx->tenantId(), $ext);
            $owner = $extId !== null ? $this->owners->ownerForExtension($extId) : null;
            if ($owner !== null) {
                return [(string) $owner['id'], (string) ($owner['display_name'] ?: $owner['username'])];
            }
        } catch (\Throwable) {
        }

        return [null, null];
    }

    /** @return list<string> */
    private function ringGroupNumbers(TenantContext $ctx, string $ringGroupId): array
    {
        $out = [];
        try {
            $byId = [];
            foreach ($this->extensions->compileHints() as $h) {
                if ((string) $h['tenant_id'] === (string) $ctx->tenantId()) {
                    $byId[(string) $h['id']] = (string) $h['number'];
                }
            }
            foreach ($this->factory->tenant('ringgroup_members', $ctx)->where(['ringgroup_id' => $ringGroupId]) as $m) {
                if (isset($byId[(string) ($m['extension_id'] ?? '')])) {
                    $out[] = $byId[(string) $m['extension_id']];
                }
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    private function nextNumber(TenantContext $ctx): string
    {
        $row = $this->connection->selectOne(
            'SELECT incident_number FROM captaincode_incidents WHERE tenant_id = ? ORDER BY incident_number DESC LIMIT 1',
            [(string) $ctx->tenantId()],
        );
        $last = (int) preg_replace('/\D/', '', (string) ($row['incident_number'] ?? '0'));

        return 'EC-' . str_pad((string) ($last + 1), 6, '0', STR_PAD_LEFT);
    }

    /** @param array<string, mixed> $data */
    private function event(TenantContext $ctx, ?string $incidentId, string $type, array $data, ?string $at = null, ?string $actor = null, ?string $extension = null): void
    {
        $at ??= $this->now();
        $this->factory->tenant('captaincode_incident_events', $ctx)->insert([
            'incident_id' => $incidentId,
            'at' => $at,
            'at_ms' => (int) (fmod(microtime(true), 86400) * 1000),
            'type' => substr($type, 0, 32),
            'actor_user' => $actor !== null && $actor !== '' ? mb_substr($actor, 0, 190) : null,
            'actor_extension' => $extension !== null && $extension !== '' ? substr($extension, 0, 32) : null,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function alertNew(TenantContext $ctx, string $id): void
    {
        $row = $this->incidents($ctx)->find($id);
        if ($row === null) {
            return;
        }
        $s = $this->settings->get($ctx);
        $where = trim((string) ($row['location_name'] ?? ''));
        $this->alerts->publish(
            title: ((bool) $row['is_test'] ? 'Test: ' : '') . $this->title($row),
            body: ($where !== '' ? $where . '. ' : '') . 'Called from ' . ((string) ($row['trigger_extension'] ?? '') !== '' ? 'extension ' . $row['trigger_extension'] : ((string) $row['trigger_method'] === 'phone' ? 'a phone' : 'the web')) . '.',
            severity: (bool) $row['is_test'] ? NotificationSeverity::Info : NotificationSeverity::Critical,
            category: 'captaincode',
            subjectTenantId: (string) $ctx->tenantId(),
            sourceModule: 'captaincode',
            dedupeKey: 'captaincode:incident:' . $id,
            email: !(bool) $row['is_test'] && (string) ($s['alert_email'] ?? '') !== '',
            emailTo: (string) ($s['alert_email'] ?? '') !== '' ? (string) $s['alert_email'] : null,
            meta: ['href' => '/captain-code'],
        );
    }

    private function alertProblem(TenantContext $ctx, array $incident, string $what): void
    {
        $this->alerts->publish(
            title: $this->title($incident) . ': ' . $what,
            body: 'Open the incident to retry or alert someone else.',
            severity: NotificationSeverity::Warning,
            category: 'captaincode',
            subjectTenantId: (string) $ctx->tenantId(),
            sourceModule: 'captaincode',
            dedupeKey: 'captaincode:problem:' . $incident['id'] . ':' . md5($what),
            meta: ['href' => '/captain-code'],
        );
    }

    private function title(array $row): string
    {
        $snap = is_string($row['code_snapshot']) ? (json_decode($row['code_snapshot'], true) ?: []) : (array) $row['code_snapshot'];

        return (string) ($snap['name'] ?? 'Emergency') . ' ' . (string) $row['incident_number'];
    }

    private function dialError(string $status): string
    {
        return match ($status) {
            'NOANSWER' => 'No answer',
            'BUSY' => 'Busy',
            'CHANUNAVAIL' => 'Phone not reachable',
            'CONGESTION' => 'Network busy',
            'CANCEL' => 'Cancelled',
            '' => 'No result',
            default => ucfirst(strtolower($status)),
        };
    }

    private function open(TenantContext $ctx, string $id): array
    {
        $row = $this->get($ctx, $id);
        if (!in_array((string) $row['status'], self::OPEN, true)) {
            throw new ConflictException('This incident is already closed.');
        }

        return $row;
    }

    private function byUid(TenantContext $ctx, string $uid): ?array
    {
        if ($uid === '') {
            return null;
        }

        return $this->incidents($ctx)->where(['activation_uid' => $uid])[0] ?? null;
    }

    public static function zone(string $name): \DateTimeZone
    {
        try {
            return $name !== '' && in_array($name, \DateTimeZone::listIdentifiers(), true) ? new \DateTimeZone($name) : new \DateTimeZone('UTC');
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    private function toUtc(string $ts): string
    {
        $t = strtotime($ts);

        return gmdate('Y-m-d H:i:s', $t !== false ? $t : time());
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function incidents(TenantContext $ctx): Records
    {
        return $this->factory->tenant('captaincode_incidents', $ctx);
    }
}
