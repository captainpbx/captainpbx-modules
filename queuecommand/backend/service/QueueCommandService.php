<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queuecommand\Service;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Queue\QueueDirectory;
use CaptainPbx\CaptainCore\Queue\QueueLiveState;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\Queues\Port\CallCoach;
use CaptainPbx\Modules\Queues\Port\CallerControl;

/**
 * Live desk. Membership actions via QueueMembership; coach / caller control via ports.
 */
final class QueueCommandService
{
    public function __construct(
        private readonly QueueDirectory $queues,
        private readonly QueueMembership $membership,
        private readonly QueueLiveState $live,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CallCoach $coach,
        private readonly CallerControl $callers,
    ) {
    }

    /** @return array<string, mixed> */
    public function board(): array
    {
        $this->auth('queuecommand.operate');

        return $this->snapshot($this->current->requireTenant(), null);
    }

    /** @return array<string, mixed> */
    public function wallboard(): array
    {
        $identity = $this->session->requireIdentity();
        $ctx = $this->current->requireTenant();
        if (
            !$this->authorizer->can($identity, 'portal.read')
            && !$this->authorizer->can($identity, 'queuecommand.agent')
            && !$this->authorizer->can($identity, 'queuecommand.wallboard')
            && !$this->authorizer->can($identity, 'queuecommand.operate')
        ) {
            $this->authorizer->authorize($identity, 'queuecommand.wallboard');
        }
        $ext = $this->membership->extensionIdForUser($ctx, $identity->id);
        $desks = $this->desksFor($ctx, $ext);
        $byQueue = [];
        $supervises = false;
        foreach ($desks as $row) {
            $byQueue[$row['queue_id']] = $row['desk'];
            if ($this->deskSupervises($row['desk'])) {
                $supervises = true;
            }
        }
        if (!$supervises) {
            throw new AccessDeniedException('queuecommand.wallboard');
        }
        $snap = $this->snapshot($ctx, $ext, $byQueue);
        $out = [];
        foreach ($snap['queues'] as $queue) {
            if (empty($queue['can_supervise'])) {
                continue;
            }
            // Keep callers/active for wait clock + WS merge (same as desk). Drop members for TV payload size.
            unset($queue['members']);
            $out[] = $queue;
        }
        $snap['queues'] = $out;
        $snap['extension_id'] = $ext;
        $snap['view'] = 'supervisor';

        return $snap;
    }

    /** @return array<string, mixed> */
    public function mine(): array
    {
        return $this->desk();
    }

    /**
     * Portal desk: agent sees own queues; supervisor sees the queues they supervise.
     *
     * @return array<string, mixed>
     */
    public function desk(): array
    {
        $identity = $this->session->requireIdentity();
        if (
            !$this->authorizer->can($identity, 'portal.read')
            && !$this->authorizer->can($identity, 'queuecommand.agent')
            && !$this->authorizer->can($identity, 'queuecommand.operate')
        ) {
            $this->authorizer->authorize($identity, 'portal.read');
        }
        $ctx = $this->current->requireTenant();
        $ext = $this->membership->extensionIdForUser($ctx, $identity->id);
        $desks = $this->desksFor($ctx, $ext);
        $byQueue = [];
        $view = 'none';
        foreach ($desks as $row) {
            $byQueue[$row['queue_id']] = $row['desk'];
            if ($this->deskSupervises($row['desk'])) {
                $view = 'supervisor';
            } elseif ($view === 'none') {
                $view = 'agent';
            }
        }
        $snap = $this->snapshot($ctx, $ext, $byQueue);
        $snap['extension_id'] = $ext;
        $snap['view'] = $view;
        $snap['pause_reasons'] = $this->pauseReasonsFor($ctx);
        // Coach UI: RBAC coach/operate OR any queue where this extension's desk is supervisor/both.
        // Queue seat "both" must not require tenant_admin - assertCanCoach still enforces per queue.
        $snap['can_coach'] = $this->authorizer->can($identity, 'queuecommand.coach')
            || $this->authorizer->can($identity, 'queuecommand.operate')
            || $view === 'supervisor';

        return $snap;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, mode: string, message?: string}
     */
    public function coach(array $payload): array
    {
        $ctx = $this->current->requireTenant();
        $identity = $this->session->requireIdentity();
        $mode = (string) ($payload['mode'] ?? '');
        $queueId = trim((string) ($payload['queue_id'] ?? ''));
        $agentId = trim((string) ($payload['extension_id'] ?? ''));
        if ($queueId === '') {
            throw new ValidationException(['queue_id' => ['required']]);
        }
        if ($agentId === '') {
            throw new ValidationException(['extension_id' => ['required']]);
        }
        // Desk supervisors (supervisor/both) may coach without RBAC queuecommand.coach.
        // Platform/tenant operate still short-circuits inside assertCanCoach.
        if (
            !$this->authorizer->can($identity, 'queuecommand.coach')
            && !$this->authorizer->can($identity, 'queuecommand.operate')
        ) {
            if (!$this->authorizer->can($identity, 'portal.read') && !$this->authorizer->can($identity, 'queuecommand.agent')) {
                $this->authorizer->authorize($identity, 'portal.read');
            }
        }
        $this->assertCanCoach($ctx, $queueId, $agentId);
        $mine = $this->membership->extensionIdForUser($ctx, $identity->id);
        if ($mine === null || $mine === '') {
            throw new ValidationException(['extension_id' => ['supervisor_phone']]);
        }

        return $this->coach->start($ctx, $mode, $mine, $agentId, $queueId);
    }

    /** @param array<string, mixed> $payload */
    public function act(array $payload): void
    {
        $ctx = $this->current->requireTenant();
        $action = (string) ($payload['action'] ?? '');
        $queueId = trim((string) ($payload['queue_id'] ?? ''));
        if ($action === 'caller.reorder') {
            if ($queueId === '') {
                throw new ValidationException(['queue_id' => ['required']]);
            }
            $this->assertCanSuperviseQueue($ctx, $queueId);
            $ids = $payload['uniqueids'] ?? [];
            if (!is_array($ids) || $ids === []) {
                throw new ValidationException(['uniqueids' => ['required']]);
            }
            $this->callers->reorder($ctx, $queueId, array_values(array_map(
                static fn (mixed $v): string => (string) $v,
                $ids,
            )));

            return;
        }
        if ($action === 'caller.assign') {
            if ($queueId === '') {
                throw new ValidationException(['queue_id' => ['required']]);
            }
            $this->assertCanSuperviseQueue($ctx, $queueId);
            $this->callers->assign(
                $ctx,
                $queueId,
                trim((string) ($payload['uniqueid'] ?? '')),
                trim((string) ($payload['extension_id'] ?? '')),
            );

            return;
        }
        $extensionId = trim((string) ($payload['extension_id'] ?? ''));
        $all = !empty($payload['all']);
        if ($extensionId === '') {
            throw new ValidationException(['extension_id' => ['required']]);
        }
        if ($all) {
            $this->actAll($ctx, $action, $extensionId, (string) ($payload['reason'] ?? 'other'));

            return;
        }
        if ($queueId === '') {
            throw new ValidationException(['queue_id' => ['required']]);
        }
        $this->assertCanAct($ctx, $queueId, $extensionId);
        match ($action) {
            'login' => $this->membership->login($ctx, $queueId, $extensionId),
            'logout' => $this->membership->logout($ctx, $queueId, $extensionId),
            'pause' => $this->membership->pause($ctx, $queueId, $extensionId, (string) ($payload['reason'] ?? 'other')),
            'unpause' => $this->membership->unpause($ctx, $queueId, $extensionId),
            'penalty' => $this->membership->setPenalty($ctx, $queueId, $extensionId, (int) ($payload['penalty'] ?? 0)),
            default => throw new ValidationException(['action' => ['invalid']]),
        };
    }

    private function actAll(TenantContext $ctx, string $action, string $extensionId, string $reason): void
    {
        foreach ($this->desksFor($ctx, $extensionId) as $row) {
            if (!$this->deskTakesCalls($row['desk'])) {
                continue;
            }
            $this->assertCanAct($ctx, $row['queue_id'], $extensionId);
            if ($action === 'login' || $action === 'logout') {
                $mode = $this->memberMode($ctx, $row['queue_id'], $extensionId);
                if ($mode !== 'dynamic') {
                    continue;
                }
            }
            match ($action) {
                'login' => $this->membership->login($ctx, $row['queue_id'], $extensionId),
                'logout' => $this->membership->logout($ctx, $row['queue_id'], $extensionId),
                'pause' => $this->membership->pause($ctx, $row['queue_id'], $extensionId, $reason),
                'unpause' => $this->membership->unpause($ctx, $row['queue_id'], $extensionId),
                default => throw new ValidationException(['action' => ['invalid']]),
            };
        }
    }

    private function memberMode(TenantContext $ctx, string $queueId, string $extensionId): string
    {
        foreach ($this->membership->members($ctx, $queueId) as $member) {
            if ((string) ($member['extension_id'] ?? '') === $extensionId) {
                return (string) ($member['mode'] ?? '');
            }
        }

        return '';
    }

    private function deskTakesCalls(string $desk): bool
    {
        return $this->normalizeDesk($desk) !== 'supervisor';
    }

    /**
     * @param array<string, 'agent'|'supervisor'|'both'> $deskByQueue
     * @return array{queues: list<array<string, mixed>>, live: bool}
     */
    private function snapshot(TenantContext $ctx, ?string $onlyExtension, array $deskByQueue = []): array
    {
        $queues = [];
        foreach ($this->queues->listQueues($ctx) as $queue) {
            if (empty($queue['enabled'])) {
                continue;
            }
            $id = (string) $queue['id'];
            $members = $this->membership->members($ctx, $id);
            $desk = $deskByQueue[$id] ?? null;
            $supervise = $desk !== null && $this->deskSupervises($desk);
            if ($onlyExtension !== null && $desk === null) {
                $mine = array_values(array_filter(
                    $members,
                    static fn (array $m): bool => (string) $m['extension_id'] === $onlyExtension,
                ));
                if ($mine === []) {
                    continue;
                }
                $members = $mine;
            } elseif ($onlyExtension !== null && !$supervise) {
                $members = array_values(array_filter(
                    $members,
                    static fn (array $m): bool => (string) $m['extension_id'] === $onlyExtension,
                ));
                if ($members === []) {
                    continue;
                }
            }
            $live = $this->live->get($ctx->tenantId(), $id) ?? [
                'waiting' => 0,
                'talking' => 0,
                'offered_today' => 0,
                'answered_today' => 0,
                'abandoned_today' => 0,
                'callers' => [],
                'active' => [],
                'seq' => 0,
            ];
            $callers = is_array($live['callers'] ?? null) ? $live['callers'] : [];
            $active = is_array($live['active'] ?? null) ? $live['active'] : [];
            $offers = is_array($live['offers'] ?? null) ? $live['offers'] : [];
            $queues[] = [
                'id' => $id,
                'name' => (string) $queue['name'],
                'number' => (string) $queue['number'],
                'servicelevel' => (int) ($queue['servicelevel'] ?? 0),
                'members' => $members,
                'my_desk' => $desk ?? 'agent',
                'can_supervise' => $supervise,
                'waiting' => count($callers),
                'talking' => count($active),
                'agents' => $this->agentsCount($members),
                'ready' => $this->readyCount($members, $active),
                'paused' => $this->pausedCount($members),
                'offered_today' => (int) ($live['offered_today'] ?? 0),
                'answered_today' => (int) ($live['answered_today'] ?? 0),
                'abandoned_today' => (int) ($live['abandoned_today'] ?? 0),
                'longest_wait' => $this->longestWaitSeconds($callers),
                'callers' => $supervise || $onlyExtension === null ? $callers : [],
                'active' => $active,
                'offers' => $offers,
                'seq' => (int) ($live['seq'] ?? 0),
                'updated_at' => $live['updated_at'] ?? null,
            ];
        }

        return [
            'queues' => $queues,
            'live' => true,
            'pause_reasons' => $this->pauseReasonsFor($ctx),
            'timezone' => 'UTC',
        ];
    }

    /**
     * @return list<array{code: string, label: string, sort?: int}>
     */
    private function pauseReasonsFor(TenantContext $ctx): array
    {
        if (method_exists($this->queues, 'pauseReasonCatalog')) {
            try {
                return $this->queues->pauseReasonCatalog($ctx);
            } catch (\Throwable) {
                return [];
            }
        }

        return [];
    }

    private function assertCanCoach(TenantContext $ctx, string $queueId, string $agentId): void
    {
        $identity = $this->session->requireIdentity();
        if ($identity->isPlatformAdmin || $this->authorizer->can($identity, 'queuecommand.operate')) {
            return;
        }
        $mine = $this->membership->extensionIdForUser($ctx, $identity->id);
        if ($mine === null || $mine === '') {
            throw new AccessDeniedException('queuecommand.coach');
        }
        foreach ($this->desksFor($ctx, $mine) as $row) {
            if ($row['queue_id'] === $queueId && $this->deskSupervises($row['desk'])) {
                if ($agentId === $mine) {
                    throw new ValidationException(['extension_id' => ['self']]);
                }

                return;
            }
        }

        throw new AccessDeniedException('queuecommand.coach');
    }

    private function assertCanAct(TenantContext $ctx, string $queueId, string $extensionId): void
    {
        $identity = $this->session->requireIdentity();
        if ($identity->isPlatformAdmin || in_array('queuecommand.operate', $identity->permissions, true)) {
            $this->authorizer->authorize($identity, 'queuecommand.operate');

            return;
        }
        if (!$this->authorizer->can($identity, 'portal.read') && !$this->authorizer->can($identity, 'queuecommand.agent')) {
            throw new AccessDeniedException('portal.read');
        }
        $mine = $this->membership->extensionIdForUser($ctx, $identity->id);
        if ($mine === null) {
            throw new ValidationException(['extension_id' => ['not_yours']]);
        }
        $desks = $this->desksFor($ctx, $mine);
        foreach ($desks as $row) {
            if ($row['queue_id'] !== $queueId) {
                continue;
            }
            if ($extensionId === $mine || $this->deskSupervises($row['desk'])) {
                return;
            }
        }

        throw new ValidationException(['extension_id' => ['not_yours']]);
    }

    private function assertCanSuperviseQueue(TenantContext $ctx, string $queueId): void
    {
        $identity = $this->session->requireIdentity();
        if ($identity->isPlatformAdmin || $this->authorizer->can($identity, 'queuecommand.operate')) {
            return;
        }
        if (!$this->authorizer->can($identity, 'portal.read')) {
            throw new AccessDeniedException('portal.read');
        }
        $mine = $this->membership->extensionIdForUser($ctx, $identity->id);
        if ($mine === null || $mine === '') {
            throw new AccessDeniedException('queuecommand.operate');
        }
        foreach ($this->desksFor($ctx, $mine) as $row) {
            if ($row['queue_id'] === $queueId && $this->deskSupervises($row['desk'])) {
                return;
            }
        }

        throw new AccessDeniedException('queuecommand.operate');
    }

    /**
     * @return list<array{queue_id: string, desk: 'agent'|'supervisor'|'both'}>
     */
    private function desksFor(TenantContext $ctx, ?string $extensionId): array
    {
        if ($extensionId === null || $extensionId === '') {
            return [];
        }
        try {
            if (method_exists($this->membership, 'desksForExtension')) {
                return $this->membership->desksForExtension($ctx, $extensionId);
            }
        } catch (\Throwable) {
            // Older worker / missing desk column - infer from membership rows.
        }
        $out = [];
        foreach ($this->queues->listQueues($ctx) as $queue) {
            $id = (string) ($queue['id'] ?? '');
            if ($id === '') {
                continue;
            }
            foreach ($this->membership->members($ctx, $id) as $member) {
                if ((string) ($member['extension_id'] ?? '') !== $extensionId) {
                    continue;
                }
                $out[] = ['queue_id' => $id, 'desk' => $this->normalizeDesk((string) ($member['desk'] ?? 'agent'))];
                break;
            }
        }

        return $out;
    }

    /** @return 'agent'|'supervisor'|'both' */
    private function normalizeDesk(string $desk): string
    {
        return match ($desk) {
            'supervisor', 'both' => $desk,
            default => 'agent',
        };
    }

    private function deskSupervises(string $desk): bool
    {
        $desk = $this->normalizeDesk($desk);

        return $desk === 'supervisor' || $desk === 'both';
    }

    /** @param list<array<string, mixed>> $members */
    private function agentsCount(array $members): int
    {
        $n = 0;
        foreach ($members as $member) {
            if (!$this->deskTakesCalls((string) ($member['desk'] ?? 'agent'))) {
                continue;
            }
            ++$n;
        }

        return $n;
    }

    /**
     * Logged-in (or static), not paused, not on an active queue call - supervisors never count.
     *
     * @param list<array<string, mixed>> $members
     * @param list<mixed> $active
     */
    private function readyCount(array $members, array $active = []): int
    {
        $busy = [];
        foreach ($active as $row) {
            if (!is_array($row)) {
                continue;
            }
            $num = trim((string) ($row['agent_number'] ?? ''));
            if ($num !== '') {
                $busy[$num] = true;
            }
        }
        $ready = 0;
        foreach ($members as $member) {
            if (!$this->deskTakesCalls((string) ($member['desk'] ?? 'agent'))) {
                continue;
            }
            $in = ($member['mode'] ?? '') === 'static' || !empty($member['logged_in']);
            if (!$in || !empty($member['paused'])) {
                continue;
            }
            $num = trim((string) ($member['number'] ?? ''));
            if ($num !== '' && isset($busy[$num])) {
                continue;
            }
            ++$ready;
        }

        return $ready;
    }

    /** @param list<array<string, mixed>> $members */
    private function pausedCount(array $members): int
    {
        $paused = 0;
        foreach ($members as $member) {
            if (!$this->deskTakesCalls((string) ($member['desk'] ?? 'agent'))) {
                continue;
            }
            $in = ($member['mode'] ?? '') === 'static' || !empty($member['logged_in']);
            if ($in && !empty($member['paused'])) {
                ++$paused;
            }
        }

        return $paused;
    }

    /** @param list<mixed> $callers */
    private function longestWaitSeconds(array $callers): int
    {
        $longest = 0;
        $now = time();
        foreach ($callers as $caller) {
            if (!is_array($caller) || empty($caller['joined_at'])) {
                continue;
            }
            $ts = strtotime((string) $caller['joined_at']);
            if ($ts === false) {
                continue;
            }
            $longest = max($longest, max(0, $now - $ts));
        }

        return $longest;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
