<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Queue\QueueDirectory;
use CaptainPbx\CaptainCore\Queue\QueueLiveState;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\Modules\Queues\Port\CallerControl;

/**
 * Supervisor waiting-list drag-reorder and force-assign via AMI.
 * Reorder uses QueueChangePriorityCaller (Immediate) so position changes without leave/rejoin.
 * Assign still Redirects; stamps live ops so Leave is not treated as abandon.
 */
final class QueueCallerControl implements CallerControl
{
    public function __construct(
        private readonly AmiClient $ami,
        private readonly QueueLiveState $live,
        private readonly QueueDirectory $queues,
        private readonly QueueMembership $membership,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly DeviceDirectory $devices,
        private readonly AppLogger $log,
    ) {
    }

    public function reorder(TenantContext $context, string $queueId, array $uniqueids): void
    {
        $queue = $this->requireQueue($context, $queueId);
        $slug = $this->tenants->slug($context->tenantId()) ?? '';
        if ($slug === '') {
            throw new ValidationException(['queue_id' => ['tenant']]);
        }
        $snap = $this->live->get($context->tenantId(), $queueId) ?? [];
        $callers = is_array($snap['callers'] ?? null) ? $snap['callers'] : [];
        $byUnique = [];
        foreach ($callers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = trim((string) ($row['uniqueid'] ?? ''));
            if ($uid !== '') {
                $byUnique[$uid] = $row;
            }
        }
        $ordered = [];
        foreach ($uniqueids as $raw) {
            $uid = trim((string) $raw);
            if ($uid === '' || !isset($byUnique[$uid])) {
                // Allow case-insensitive match for portal clients.
                $found = null;
                foreach ($byUnique as $key => $row) {
                    if (strcasecmp($key, $uid) === 0) {
                        $found = $key;
                        break;
                    }
                }
                if ($found === null) {
                    throw new ValidationException(['uniqueids' => ['unknown']]);
                }
                $uid = $found;
            }
            if (isset($ordered[$uid])) {
                continue;
            }
            $ordered[$uid] = $byUnique[$uid];
        }
        if ($ordered === []) {
            throw new ValidationException(['uniqueids' => ['required']]);
        }
        if (count($ordered) !== count($byUnique)) {
            throw new ValidationException(['uniqueids' => ['incomplete']]);
        }
        $queueNumber = (string) ($queue['number'] ?? '');
        $asteriskQueue = EndpointName::queueName($slug, $queueNumber);
        $n = count($ordered);
        $prio = $n;
        $position = 1;
        $rewritten = [];
        $ops = is_array($snap['ops'] ?? null) ? $snap['ops'] : [];
        foreach ($ordered as $uid => $row) {
            $channel = trim((string) ($row['channel'] ?? ''));
            if ($channel === '') {
                throw new ValidationException(['uniqueids' => ['no_channel']]);
            }
            // In-place priority change - leave+rejoin via Redirect did not stick QUEUE_PRIO.
            $ok = $this->ami->queueAction('QueueChangePriorityCaller', [
                'Queue' => $asteriskQueue,
                'Caller' => $channel,
                'Priority' => (string) $prio,
                'Immediate' => 'yes',
            ]);
            if (!$ok) {
                // Fallback: set vars + Redirect; dialplan applies CAPTAIN_QPRIO before Queue().
                $ops[$uid] = [
                    'op' => 'reorder',
                    'priority' => $prio,
                    'joined_at' => (string) ($row['joined_at'] ?? ''),
                    'caller' => (string) ($row['caller'] ?? ''),
                    'channel' => $channel,
                    'expires_at' => time() + 45,
                ];
                $this->ami->setVar($channel, 'CAPTAIN_QPRIO', (string) $prio);
                $this->ami->setVar($channel, 'QUEUE_PRIO', (string) $prio);
                $this->ami->setVar($channel, 'CAPTAIN_QOP', 'reorder');
                $ok = $this->ami->redirect($channel, EndpointName::queues($slug), $queueNumber, '1');
            }
            $this->log->info('queuecommand', 'caller.reorder', $ok ? 'Priority changed' : 'Priority change failed', [
                'tenant_id' => $context->tenantId(),
                'queue_id' => $queueId,
                'uniqueid' => $uid,
                'priority' => $prio,
                'channel' => $channel,
                'queue' => $asteriskQueue,
            ]);
            if (!$ok) {
                throw new ValidationException(['ami' => ['priority_failed']]);
            }
            $row['priority'] = $prio;
            $row['position'] = $position;
            $rewritten[] = $row;
            --$prio;
            ++$position;
        }
        $snap['callers'] = $rewritten;
        $snap['ops'] = $ops;
        $snap['seq'] = (int) ($snap['seq'] ?? 0) + 1;
        $snap['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->live->put($context->tenantId(), $queueId, $snap);
    }

    public function assign(TenantContext $context, string $queueId, string $uniqueid, string $extensionId): void
    {
        $queue = $this->requireQueue($context, $queueId);
        $slug = $this->tenants->slug($context->tenantId()) ?? '';
        if ($slug === '') {
            throw new ValidationException(['queue_id' => ['tenant']]);
        }
        $uniqueid = trim($uniqueid);
        $extensionId = strtoupper(trim($extensionId));
        if ($uniqueid === '' || $extensionId === '') {
            throw new ValidationException(['uniqueid' => ['required']]);
        }
        $member = $this->requireAssignableMember($context, $queueId, $extensionId);
        $agentNumber = (string) ($member['number'] ?? '');
        if ($agentNumber === '' || preg_match('/^[0-9]{2,8}$/', $agentNumber) !== 1) {
            throw new ValidationException(['extension_id' => ['invalid']]);
        }
        if ($this->agentBusy($extensionId)) {
            throw new ValidationException(['extension_id' => ['not_ready']]);
        }
        $snap = $this->live->get($context->tenantId(), $queueId) ?? [];
        $callers = is_array($snap['callers'] ?? null) ? $snap['callers'] : [];
        $row = null;
        foreach ($callers as $caller) {
            if (!is_array($caller)) {
                continue;
            }
            if ((string) ($caller['uniqueid'] ?? '') === $uniqueid
                || strcasecmp((string) ($caller['uniqueid'] ?? ''), $uniqueid) === 0) {
                $row = $caller;
                $uniqueid = (string) ($caller['uniqueid'] ?? $uniqueid);
                break;
            }
        }
        if ($row === null) {
            throw new ValidationException(['uniqueid' => ['not_waiting']]);
        }
        $channel = trim((string) ($row['channel'] ?? ''));
        if ($channel === '') {
            throw new ValidationException(['uniqueid' => ['no_channel']]);
        }
        $ops = is_array($snap['ops'] ?? null) ? $snap['ops'] : [];
        $ops[$uniqueid] = [
            'op' => 'assign',
            'agent_number' => $agentNumber,
            'agent_extension_id' => $extensionId,
            'joined_at' => (string) ($row['joined_at'] ?? ''),
            'caller' => (string) ($row['caller'] ?? ''),
            'channel' => $channel,
            'expires_at' => time() + 120,
        ];
        $snap['ops'] = $ops;
        $snap['seq'] = (int) ($snap['seq'] ?? 0) + 1;
        $snap['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->live->put($context->tenantId(), $queueId, $snap);

        $this->ami->setVar($channel, 'CAPTAIN_QOP', 'assign');
        $this->ami->setVar($channel, 'CAPTAIN_QASSIGN', $agentNumber);
        $ok = $this->ami->redirect($channel, EndpointName::queueAssign($slug), $agentNumber, '1');
        $this->log->info('queuecommand', 'caller.assign', $ok ? 'Assign redirect' : 'Assign failed', [
            'tenant_id' => $context->tenantId(),
            'queue_id' => $queueId,
            'uniqueid' => $uniqueid,
            'agent' => $agentNumber,
            'channel' => $channel,
            'queue' => (string) ($queue['number'] ?? ''),
        ]);
        if (!$ok) {
            unset($ops[$uniqueid]);
            $snap['ops'] = $ops;
            $this->live->put($context->tenantId(), $queueId, $snap);
            throw new ValidationException(['ami' => ['redirect_failed']]);
        }
    }

    /** @return array<string, mixed> */
    private function requireQueue(TenantContext $context, string $queueId): array
    {
        foreach ($this->queues->listQueues($context) as $queue) {
            if ((string) ($queue['id'] ?? '') === $queueId) {
                return $queue;
            }
        }
        throw new ValidationException(['queue_id' => ['unknown']]);
    }

    /** @return array<string, mixed> */
    private function requireAssignableMember(TenantContext $context, string $queueId, string $extensionId): array
    {
        foreach ($this->membership->members($context, $queueId) as $member) {
            if (strtoupper((string) ($member['extension_id'] ?? '')) !== $extensionId) {
                continue;
            }
            $desk = (string) ($member['desk'] ?? 'agent');
            if ($desk === 'supervisor') {
                throw new ValidationException(['extension_id' => ['desk_only']]);
            }
            $mode = (string) ($member['mode'] ?? '');
            if ($mode !== 'static' && empty($member['logged_in'])) {
                throw new ValidationException(['extension_id' => ['not_logged_in']]);
            }
            if (!empty($member['paused'])) {
                throw new ValidationException(['extension_id' => ['paused']]);
            }
            $number = (string) ($member['number'] ?? '');
            if ($number === '') {
                $ext = $this->extensions->findInCurrentTenant($extensionId);
                $number = (string) ($ext['number'] ?? '');
            }
            $member['number'] = $number;

            return $member;
        }
        throw new ValidationException(['extension_id' => ['not_member']]);
    }

    private function agentBusy(string $extensionId): bool
    {
        $states = $this->ami->endpointStates();
        foreach ($this->devices->forExtension($extensionId) as $device) {
            $endpoint = trim((string) ($device['sip_username'] ?? ''));
            if ($endpoint === '') {
                $endpoint = trim((string) ($device['endpoint'] ?? ''));
            }
            if ($endpoint === '' || empty($device['enabled'])) {
                continue;
            }
            $state = strtolower(str_replace([' ', '-'], '', (string) ($states[$endpoint] ?? '')));
            if (in_array($state, ['inuse', 'busy', 'ringing', 'ringinuse', 'onhold', 'hold'], true)) {
                return true;
            }
        }

        return false;
    }
}
