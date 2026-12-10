<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Queue\QueueDirectory;
use CaptainPbx\CaptainCore\Queue\QueueFacts;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;

final class QueueService implements QueueDirectory, QueueMembership, QueueFacts
{
    /** @var list<string> */
    public const STRATEGIES = ['ringall', 'leastrecent', 'fewestcalls', 'random', 'rrmemory', 'linear', 'wrandom'];

    /** @var list<string> */
    public const EMPTY_MODES = ['yes', 'no', 'strict', 'loose', 'unavailable', 'paused', 'penalty', 'invalid', 'unknown', 'inuse', 'ringing'];

    /** @var list<string> */
    public const AUTOPAUSE = ['no', 'yes', 'all'];

    /** @var list<string> */
    public const HOLD_ANNOUNCE = ['no', 'yes', 'once'];

    /** @var list<string> */
    public const POSITION_ANNOUNCE = ['no', 'yes', 'limit', 'more'];

    /** @var list<string> */
    public const RECORDING = ['never', 'ondemand', 'always'];

    /** @var list<array{code: string, label: string, sort: int}> */
    private const DEFAULT_REASONS = [
        ['code' => 'break', 'label' => 'Break', 'sort' => 10],
        ['code' => 'lunch', 'label' => 'Lunch', 'sort' => 20],
        ['code' => 'meeting', 'label' => 'Meeting', 'sort' => 30],
        ['code' => 'after_call', 'label' => 'After call', 'sort' => 40],
        ['code' => 'other', 'label' => 'Other', 'sort' => 50],
    ];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly DeviceDirectory $devices,
        private readonly DestinationRegistry $destinations,
        private readonly MohClassLookup $moh,
        private readonly PromptLookup $prompts,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly AmiClient $ami,
    ) {
    }

    public static function normalizeDesk(string $desk): string
    {
        return match (strtolower(trim($desk))) {
            'supervisor', 'both' => strtolower(trim($desk)),
            default => 'agent',
        };
    }

    public static function deskTakesCalls(string $desk): bool
    {
        return self::normalizeDesk($desk) !== 'supervisor';
    }

    public static function deskSupervises(string $desk): bool
    {
        $desk = self::normalizeDesk($desk);

        return $desk === 'supervisor' || $desk === 'both';
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function strategyCatalog(): array
    {
        return [
            ['id' => 'ringall', 'label' => 'Ring all', 'help' => 'Ring every available agent at the same time. The first to answer takes the call.'],
            ['id' => 'leastrecent', 'label' => 'Least recent', 'help' => 'Offer the call to the agent who has been idle the longest.'],
            ['id' => 'fewestcalls', 'label' => 'Fewest calls', 'help' => 'Offer the call to the agent who has handled the fewest calls in this queue.'],
            ['id' => 'random', 'label' => 'Random', 'help' => 'Choose an available agent at random.'],
            ['id' => 'rrmemory', 'label' => 'Round robin', 'help' => 'Rotate through agents in order, starting after the last agent who was tried.'],
            ['id' => 'linear', 'label' => 'Linear', 'help' => 'Always start from the first agent in the list and move down.'],
            ['id' => 'wrandom', 'label' => 'Weighted random', 'help' => 'Choose at random, but agents with a lower penalty are more likely to be selected.'],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function emptyModeCatalog(): array
    {
        return [
            ['id' => 'yes', 'label' => 'Allow callers to wait', 'help' => 'Callers can enter and wait even if no agent is available right now.'],
            ['id' => 'no', 'label' => 'Reject if no agents', 'help' => 'Do not enter the queue when nobody can take the call. The call uses the no-agents destination.'],
            ['id' => 'strict', 'label' => 'Only if an agent is ready', 'help' => 'Enter only when an agent is free, registered, and not paused or ringing.'],
            ['id' => 'loose', 'label' => 'If agents are assigned', 'help' => 'Enter when the queue has agents, including agents who are paused or whose phone is ringing.'],
            ['id' => 'unavailable', 'label' => 'Count unavailable phones', 'help' => 'Treat an unavailable phone as present when deciding whether the queue is empty.'],
            ['id' => 'paused', 'label' => 'Count paused agents', 'help' => 'Treat a paused agent as present when deciding whether the queue is empty.'],
            ['id' => 'penalty', 'label' => 'Consider penalty', 'help' => 'Also look at penalty when deciding whether anyone can take the call.'],
            ['id' => 'invalid', 'label' => 'Count unregistered phones', 'help' => 'Treat an unregistered phone as present when deciding whether the queue is empty.'],
            ['id' => 'unknown', 'label' => 'Count unknown state', 'help' => 'Treat an unknown phone state as present when deciding whether the queue is empty.'],
            ['id' => 'inuse', 'label' => 'Count agents already on a call', 'help' => 'Treat an agent who is already talking as present when deciding whether the queue is empty.'],
            ['id' => 'ringing', 'label' => 'Count ringing agents', 'help' => 'Treat an agent whose phone is already ringing as present when deciding whether the queue is empty.'],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function recordingCatalog(): array
    {
        return [
            ['id' => 'never', 'label' => 'Never', 'help' => 'Do not start a recording automatically. An agent can still record on demand if their extension allows it.'],
            ['id' => 'ondemand', 'label' => 'On demand', 'help' => 'Do not start a recording automatically. The agent can start one with the feature code.'],
            ['id' => 'always', 'label' => 'Always', 'help' => 'Record every call in this queue. Recordings are stored with the other call recordings.'],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function autopauseCatalog(): array
    {
        return [
            ['id' => 'no', 'label' => 'Do not pause', 'help' => 'An unanswered ring does not change the agent’s status. They stay eligible for the next caller.'],
            ['id' => 'yes', 'label' => 'Pause in this queue', 'help' => 'After an unanswered ring, pause the agent in this queue only. Other queues can still offer them calls.'],
            ['id' => 'all', 'label' => 'Pause in every queue', 'help' => 'After an unanswered ring, pause the agent in every queue they belong to until someone sets them ready.'],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function holdAnnounceCatalog(): array
    {
        return [
            ['id' => 'no', 'label' => 'Do not announce hold time', 'help' => 'Callers are not told how long they have been waiting.'],
            ['id' => 'yes', 'label' => 'Announce hold time each cycle', 'help' => 'Tell the caller the estimated hold time every time the position announcement plays.'],
            ['id' => 'once', 'label' => 'Announce hold time once', 'help' => 'Tell the caller the estimated hold time only the first time, then stop repeating it.'],
        ];
    }

    /** @return list<array{id: string, label: string, help: string}> */
    public static function positionAnnounceCatalog(): array
    {
        return [
            ['id' => 'no', 'label' => 'Do not announce position', 'help' => 'Callers are not told how many people are ahead of them.'],
            ['id' => 'yes', 'label' => 'Always announce position', 'help' => 'Tell every waiting caller their place in line, including “you are next”.'],
            ['id' => 'limit', 'label' => 'Only when near the front', 'help' => 'Announce position only when the caller is within the position limit. Callers further back hear nothing about place.'],
            ['id' => 'more', 'label' => 'Say “more than” past the limit', 'help' => 'Announce the exact position near the front. Further back, say there are more than the limit waiting.'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('queues.read');
        $ctx = $this->current->requireTenant();
        $this->seedReasons($ctx);

        return $this->listQueues($ctx);
    }

    /** @return array{used: int, max: int} */
    public function supervisorSeats(): array
    {
        $this->auth('queues.read');

        return $this->seatUsage($this->current->requireTenant());
    }

    /** @return list<array{id: string, number: string, display_name: string}> */
    public function extensionOptions(): array
    {
        $this->auth('queues.read');
        $tenantId = $this->current->requireTenant()->tenantId();
        $out = [];
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] !== $tenantId) {
                continue;
            }
            $out[] = [
                'id' => (string) $hint['id'],
                'number' => (string) $hint['number'],
                'display_name' => (string) $hint['display_name'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['number'], $b['number']));

        return $out;
    }

    /** @return list<array{id: string, name: string, asterisk_class: string}> */
    public function mohOptions(): array
    {
        $this->auth('queues.read');

        return $this->moh->listClasses($this->current->requireTenant());
    }

    /** @return list<array{id: string, name: string, status: string}> */
    public function promptOptions(): array
    {
        $this->auth('queues.read');

        return $this->prompts->listReady($this->current->requireTenant());
    }

    /** @return list<array{code: string, label: string, sort: int}> */
    public function pauseReasons(): array
    {
        $this->auth('queues.read');

        return $this->pauseReasonCatalog($this->current->requireTenant());
    }

    /**
     * Catalog for the portal desk (no queues.read - desk users only have portal.read).
     *
     * @return list<array{code: string, label: string, sort: int}>
     */
    public function pauseReasonCatalog(TenantContext $ctx): array
    {
        $this->seedReasons($ctx);
        $out = [];
        foreach ($this->factory->tenant('queue_pause_reasons', $ctx)->filter([], 'sort') as $row) {
            $out[] = [
                'code' => (string) $row['code'],
                'label' => (string) $row['label'],
                'sort' => (int) $row['sort'],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('queues.read');

        return $this->requirePublic($this->current->requireTenant(), $id);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('queues.write');
        $ctx = $this->current->requireTenant();
        $this->seedReasons($ctx);
        [$fields, $members] = $this->normalize($payload, [], $ctx);
        $id = $this->factory->tenant('queues', $ctx)->insert($fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->requirePublic($ctx, $id);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('queues.write');
        $ctx = $this->current->requireTenant();
        $old = $this->requirePublic($ctx, $id);
        [$fields, $members] = $this->normalize($payload, $old, $ctx);
        $this->factory->tenant('queues', $ctx)->update($id, $fields);
        $this->replaceMembers($ctx, $id, $members);
        $this->apply->markPending();

        return $this->requirePublic($ctx, $id);
    }

    public function delete(string $id): void
    {
        $this->auth('queues.write');
        $ctx = $this->current->requireTenant();
        $this->requireRow($ctx, $id);
        foreach ($this->factory->tenant('queue_members', $ctx)->where(['queue_id' => $id]) as $row) {
            $this->factory->tenant('queue_members', $ctx)->delete((string) $row['id']);
        }
        $this->factory->tenant('queues', $ctx)->delete($id);
        $this->apply->markPending();
    }

    public function listQueues(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('queues', $context)->filter([], 'number') as $row) {
            $out[] = $this->publicRow($row, $context);
        }

        return $out;
    }

    public function findQueue(TenantContext $context, string $queueId): ?array
    {
        $row = $this->factory->tenant('queues', $context)->find($queueId);

        return $row === null ? null : $this->publicRow($row, $context);
    }

    public function members(TenantContext $context, string $queueId): array
    {
        $this->requireRow($context, $queueId);

        return $this->memberRows($context, $queueId);
    }

    public function extensionIdForUser(TenantContext $context, string $identityId): ?string
    {
        if ($identityId === '') {
            return null;
        }
        $userIds = [$identityId];
        foreach ($this->factory->global('users_user_identities')->where(['identity_id' => $identityId]) as $link) {
            $uid = (string) ($link['user_id'] ?? '');
            if ($uid !== '') {
                $userIds[] = $uid;
            }
        }
        foreach (array_values(array_unique($userIds)) as $userId) {
            $rows = $this->factory->tenant('users_user_extensions', $context)->where(['user_id' => $userId]);
            if (isset($rows[0]['extension_id'])) {
                return (string) $rows[0]['extension_id'];
            }
        }

        return null;
    }

    public function desksForExtension(TenantContext $context, string $extensionId): array
    {
        if ($extensionId === '') {
            return [];
        }
        $out = [];
        foreach ($this->factory->tenant('queue_members', $context)->where(['extension_id' => $extensionId]) as $row) {
            $out[] = [
                'queue_id' => (string) $row['queue_id'],
                'desk' => self::normalizeDesk((string) ($row['desk'] ?? 'agent')),
            ];
        }

        return $out;
    }

    public function login(TenantContext $context, string $queueId, string $extensionId): void
    {
        $member = $this->requireMember($context, $queueId, $extensionId);
        if ((string) $member['mode'] === 'static') {
            return;
        }
        $this->factory->tenant('queue_members', $context)->update((string) $member['id'], ['logged_in' => 1]);
        $paused = (int) ($member['paused'] ?? 0) === 1;
        // Drop legacy Local/... interfaces left from older interface formats.
        $this->purgeLegacyMemberInterfaces($context, $queueId, $extensionId);
        $this->amiMember('QueueAdd', $context, $queueId, $member, $paused);
        $this->publishPauseDevice($context, $extensionId, $paused);
        $this->refreshLoginDevice($context, $extensionId);
        if ($paused) {
            $this->amiMember(
                'QueuePause',
                $context,
                $queueId,
                $member,
                true,
                (string) ($member['paused_reason'] ?? 'break'),
            );
        }
    }

    public function logout(TenantContext $context, string $queueId, string $extensionId): void
    {
        $member = $this->requireMember($context, $queueId, $extensionId);
        if ((string) $member['mode'] !== 'dynamic') {
            throw new ValidationException(['member' => ['static_cannot_logout']]);
        }
        $this->factory->tenant('queue_members', $context)->update((string) $member['id'], [
            'logged_in' => 0,
            'paused' => 0,
            'paused_reason' => null,
        ]);
        $this->closePauseSession($context, $queueId, $extensionId);
        $this->publishPauseDevice($context, $extensionId, false);
        // Remove current + any leftover legacy interfaces (interface format migrations).
        $this->purgeLegacyMemberInterfaces($context, $queueId, $extensionId, true);
        $this->refreshLoginDevice($context, $extensionId);
    }

    public function pause(TenantContext $context, string $queueId, string $extensionId, string $reasonCode): void
    {
        $member = $this->requireMember($context, $queueId, $extensionId);
        $code = $this->reasonOrFail($context, $reasonCode);
        $this->factory->tenant('queue_members', $context)->update((string) $member['id'], [
            'paused' => 1,
            'paused_reason' => $code,
        ]);
        $this->openPauseSession($context, $queueId, $extensionId, $code);
        $this->recordMemberFact($context, $queueId, $extensionId, 'pause', $code);
        $this->publishPauseDevice($context, (string) $member['extension_id'], true);
        $this->amiMember('QueuePause', $context, $queueId, $member, true, $code);
    }

    public function unpause(TenantContext $context, string $queueId, string $extensionId): void
    {
        $member = $this->requireMember($context, $queueId, $extensionId);
        $this->factory->tenant('queue_members', $context)->update((string) $member['id'], [
            'paused' => 0,
            'paused_reason' => null,
        ]);
        $this->closePauseSession($context, $queueId, $extensionId);
        $this->recordMemberFact($context, $queueId, $extensionId, 'unpause', null);
        $this->publishPauseDevice($context, (string) $member['extension_id'], false);
        $this->amiMember('QueuePause', $context, $queueId, $member, false);
    }

    /**
     * After Sync & Apply: re-add logged-in dynamic agents and restore AMI + device pause
     * for every paused membership (queues.conf cannot persist pause for static members).
     */
    public function rehydrateDynamicMembers(): void
    {
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('queue_members', $ctx)->all() as $row) {
                $desk = self::normalizeDesk((string) ($row['desk'] ?? 'agent'));
                if (!self::deskTakesCalls($desk)) {
                    continue;
                }
                $paused = (int) ($row['paused'] ?? 0) === 1;
                $mode = (string) ($row['mode'] ?? 'static');
                $loggedIn = (int) ($row['logged_in'] ?? 0) === 1;
                try {
                    if ($mode === 'dynamic') {
                        if (!$loggedIn) {
                            $this->purgeLegacyMemberInterfaces($ctx, (string) $row['queue_id'], (string) $row['extension_id'], true);
                            $this->publishPauseDevice($ctx, (string) $row['extension_id'], false);
                            $this->refreshLoginDevice($ctx, (string) $row['extension_id']);
                            continue;
                        }
                        // Remove old Local/... variants then add the canonical queue-agent interface.
                        $this->purgeLegacyMemberInterfaces($ctx, (string) $row['queue_id'], (string) $row['extension_id']);
                        $this->amiMember('QueueAdd', $ctx, (string) $row['queue_id'], $row, $paused);
                    }
                    $this->publishPauseDevice($ctx, (string) $row['extension_id'], $paused);
                    $this->refreshLoginDevice($ctx, (string) $row['extension_id']);
                    if ($paused) {
                        $this->amiMember(
                            'QueuePause',
                            $ctx,
                            (string) $row['queue_id'],
                            $row,
                            true,
                            (string) ($row['paused_reason'] ?? 'break'),
                        );
                    } else {
                        // Clear sticky Asterisk pause left after reload / Sync & Apply.
                        $this->amiMember('QueuePause', $ctx, (string) $row['queue_id'], $row, false);
                    }
                } catch (\Throwable) {
                    // Apply still succeeds; next login or apply retries.
                }
            }
        }
    }

    /** Custom:captain-qpause - backup when AMI QueuePause is lost after reload. */
    private function publishPauseDevice(TenantContext $ctx, string $extensionId, bool $paused): void
    {
        $this->publishCustomDevice($ctx, $extensionId, static fn (string $slug, string $number): string => EndpointName::queuePauseDevice($slug, $number), $paused);
    }

    /** Custom:captain-qlogin - dialplan *45 picks agent-loginok vs agent-loggedoff. */
    private function refreshLoginDevice(TenantContext $ctx, string $extensionId): void
    {
        $anyIn = false;
        foreach ($this->factory->tenant('queue_members', $ctx)->where(['extension_id' => $extensionId]) as $row) {
            if ((string) ($row['mode'] ?? '') !== 'dynamic') {
                continue;
            }
            if (!self::deskTakesCalls(self::normalizeDesk((string) ($row['desk'] ?? 'agent')))) {
                continue;
            }
            if ((int) ($row['logged_in'] ?? 0) === 1) {
                $anyIn = true;
                break;
            }
        }
        $this->publishCustomDevice(
            $ctx,
            $extensionId,
            static fn (string $slug, string $number): string => EndpointName::queueLoginDevice($slug, $number),
            $anyIn,
        );
    }

    /** @param callable(string, string):string $device */
    private function publishCustomDevice(TenantContext $ctx, string $extensionId, callable $device, bool $inUse): void
    {
        $slug = null;
        $number = null;
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === $extensionId && (string) $hint['tenant_id'] === $ctx->tenantId()) {
                $slug = (string) $hint['tenant_slug'];
                $number = (string) $hint['number'];
                break;
            }
        }
        if ($slug === null || $number === null || $number === '') {
            return;
        }
        try {
            $this->ami->setCustomDeviceState($device($slug, $number), $inUse ? 'INUSE' : 'NOT_INUSE');
        } catch (\Throwable) {
            // Best-effort; feature prompts fall back to beep path only when state is wrong.
        }
    }

    public function setPenalty(TenantContext $context, string $queueId, string $extensionId, int $penalty): void
    {
        $member = $this->requireMember($context, $queueId, $extensionId);
        $penalty = max(0, min(100, $penalty));
        $this->factory->tenant('queue_members', $context)->update((string) $member['id'], ['penalty' => $penalty]);
        $member['penalty'] = $penalty;
        $this->amiMember('QueuePenalty', $context, $queueId, $member, false);
        $this->apply->markPending();
    }

    public function callFacts(TenantContext $context, int $limit = 200): array
    {
        $limit = max(1, min(500, $limit));
        $rows = $this->factory->tenant('queue_call_facts', $context)->filter([], 'offered_at', 'DESC', $limit);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'queue_id' => $row['queue_id'],
                'queue_name' => (string) $row['queue_name'],
                'uniqueid' => (string) $row['uniqueid'],
                'caller' => $row['caller'],
                'agent_interface' => $row['agent_interface'],
                'disposition' => (string) $row['disposition'],
                'wait_seconds' => (int) $row['wait_seconds'],
                'talk_seconds' => (int) $row['talk_seconds'],
                'position' => (int) $row['position'],
                'offered_at' => (string) $row['offered_at'],
                'ended_at' => $row['ended_at'],
            ];
        }

        return $out;
    }

    public function callFactsFiltered(TenantContext $context, array $query): array
    {
        $limit = max(1, min(8000, (int) ($query['limit'] ?? 8000)));
        $predicates = [];
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $queueId = trim((string) ($query['queue_id'] ?? ''));
        if ($from !== '') {
            $predicates[] = ['offered_at', '>=', $from];
        }
        if ($to !== '') {
            $predicates[] = ['offered_at', '<=', $to];
        }
        if ($queueId !== '') {
            $predicates[] = ['queue_id', '=', $queueId];
        }
        $rows = $this->factory->tenant('queue_call_facts', $context)->filter($predicates, 'offered_at', 'DESC', $limit);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'queue_id' => $row['queue_id'],
                'queue_name' => (string) $row['queue_name'],
                'uniqueid' => (string) $row['uniqueid'],
                'caller' => $row['caller'],
                'agent_interface' => $row['agent_interface'],
                'disposition' => (string) $row['disposition'],
                'wait_seconds' => (int) $row['wait_seconds'],
                'talk_seconds' => (int) $row['talk_seconds'],
                'position' => (int) $row['position'],
                'offered_at' => (string) $row['offered_at'],
                'ended_at' => $row['ended_at'],
            ];
        }

        return $out;
    }

    public function reportQueues(TenantContext $context): array
    {
        $out = [];
        foreach ($this->listQueues($context) as $row) {
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'number' => (string) ($row['number'] ?? ''),
            ];
        }

        return $out;
    }

    public function agentDirectory(TenantContext $context): array
    {
        $out = [];
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] !== $context->tenantId()) {
                continue;
            }
            $out[] = [
                'id' => (string) $hint['id'],
                'number' => (string) $hint['number'],
                'name' => (string) $hint['display_name'],
            ];
        }

        return $out;
    }

    public function attemptFactsFiltered(TenantContext $context, array $query): array
    {
        $limit = max(1, min(8000, (int) ($query['limit'] ?? 8000)));
        $predicates = [];
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $queueId = trim((string) ($query['queue_id'] ?? ''));
        if ($from !== '') {
            $predicates[] = ['occurred_at', '>=', $from];
        }
        if ($to !== '') {
            $predicates[] = ['occurred_at', '<=', $to];
        }
        if ($queueId !== '') {
            $predicates[] = ['queue_id', '=', $queueId];
        }
        try {
            $rows = $this->factory->tenant('queue_attempt_facts', $context)->filter($predicates, 'occurred_at', 'DESC', $limit);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'queue_id' => $row['queue_id'],
                'queue_name' => (string) ($row['queue_name'] ?? ''),
                'agent_interface' => (string) ($row['agent_interface'] ?? ''),
                'outcome' => (string) ($row['outcome'] ?? ''),
                'ring_seconds' => (int) ($row['ring_seconds'] ?? 0),
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
            ];
        }

        return $out;
    }

    public function pauseSessionsFiltered(TenantContext $context, array $query): array
    {
        $limit = max(1, min(8000, (int) ($query['limit'] ?? 5000)));
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $queueId = trim((string) ($query['queue_id'] ?? ''));
        $predicates = [];
        if ($to !== '') {
            $predicates[] = ['started_at', '<=', $to];
        }
        if ($queueId !== '') {
            $predicates[] = ['queue_id', '=', $queueId];
        }
        try {
            $rows = $this->factory->tenant('queue_pause_sessions', $context)->filter($predicates, 'started_at', 'DESC', $limit);
        } catch (\Throwable) {
            return [];
        }
        $fromTs = $from !== '' ? (strtotime($from) ?: 0) : 0;
        $out = [];
        foreach ($rows as $row) {
            $ended = $row['ended_at'] ?? null;
            $endTs = ($ended === null || $ended === '') ? PHP_INT_MAX : (strtotime((string) $ended) ?: 0);
            if ($fromTs > 0 && $endTs < $fromTs) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'queue_id' => (string) ($row['queue_id'] ?? ''),
                'extension_id' => (string) ($row['extension_id'] ?? ''),
                'reason' => (string) ($row['reason'] ?? ''),
                'started_at' => (string) ($row['started_at'] ?? ''),
                'ended_at' => $ended,
            ];
        }

        return $out;
    }

    public function memberFactsFiltered(TenantContext $context, array $query): array
    {
        $limit = max(1, min(8000, (int) ($query['limit'] ?? 8000)));
        $predicates = [];
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $queueId = trim((string) ($query['queue_id'] ?? ''));
        if ($from !== '') {
            $predicates[] = ['occurred_at', '>=', $from];
        }
        if ($to !== '') {
            $predicates[] = ['occurred_at', '<=', $to];
        }
        if ($queueId !== '') {
            $predicates[] = ['queue_id', '=', $queueId];
        }
        try {
            $rows = $this->factory->tenant('queue_member_facts', $context)->filter($predicates, 'occurred_at', 'ASC', $limit);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'queue_id' => $row['queue_id'],
                'extension_id' => (string) ($row['extension_id'] ?? ''),
                'interface' => (string) ($row['interface'] ?? ''),
                'kind' => (string) ($row['kind'] ?? ''),
                'reason' => $row['reason'] ?? null,
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
            ];
        }

        return $out;
    }

    public function summary(TenantContext $context): array
    {
        $offered = 0;
        $answered = 0;
        $abandoned = 0;
        $overflow = 0;
        foreach ($this->factory->tenant('queue_call_facts', $context)->filter([], 'id', 'ASC', 5000) as $row) {
            ++$offered;
            $d = (string) $row['disposition'];
            if ($d === 'answered' || $d === 'complete') {
                ++$answered;
            } elseif (in_array($d, ['abandoned', 'timeout', 'left'], true)) {
                ++$abandoned;
            } elseif (in_array($d, ['full', 'empty', 'key', 'dumped'], true)) {
                ++$overflow;
            }
        }

        return [
            'offered' => $offered,
            'answered' => $answered,
            'abandoned' => $abandoned,
            'overflow' => $overflow,
        ];
    }

    public function pauseSummary(TenantContext $context, array $query = []): array
    {
        $labels = [];
        try {
            foreach ($this->pauseReasonCatalog($context) as $row) {
                $labels[$row['code']] = $row['label'];
            }
        } catch (\Throwable) {
            $labels = [];
        }
        $by = [];
        $pauses = 0;
        $seconds = 0;
        $open = 0;
        $now = time();
        $predicates = [];
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $queueId = trim((string) ($query['queue_id'] ?? ''));
        if ($from !== '') {
            $predicates[] = ['started_at', '>=', $from];
        }
        if ($to !== '') {
            $predicates[] = ['started_at', '<=', $to];
        }
        if ($queueId !== '') {
            $predicates[] = ['queue_id', '=', $queueId];
        }
        try {
            $rows = $this->factory->tenant('queue_pause_sessions', $context)->filter($predicates, 'started_at', 'DESC', 5000);
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($rows as $row) {
            $code = strtolower(trim((string) ($row['reason'] ?? 'other')));
            if ($code === '') {
                $code = 'other';
            }
            $start = strtotime((string) ($row['started_at'] ?? '')) ?: $now;
            $endRaw = $row['ended_at'] ?? null;
            $openRow = $endRaw === null || $endRaw === '';
            $end = $openRow ? $now : (strtotime((string) $endRaw) ?: $now);
            $dur = max(0, $end - $start);
            if (!isset($by[$code])) {
                $by[$code] = [
                    'code' => $code,
                    'label' => $labels[$code] ?? $code,
                    'pauses' => 0,
                    'seconds' => 0,
                ];
            }
            ++$by[$code]['pauses'];
            $by[$code]['seconds'] += $dur;
            ++$pauses;
            $seconds += $dur;
            if ($openRow) {
                ++$open;
            }
        }
        usort($by, static fn (array $a, array $b): int => $b['seconds'] <=> $a['seconds']);

        return [
            'pauses' => $pauses,
            'paused_seconds' => $seconds,
            'open' => $open,
            'by_reason' => array_values($by),
        ];
    }

    /**
     * @return list<array{tenant_slug: string, context: TenantContext, rows: list<array<string, mixed>>}>
     */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'rows' => $this->listQueues($ctx),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function normalize(array $payload, array $old, TenantContext $ctx): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $number = trim((string) ($payload['number'] ?? $old['number'] ?? ''));
        if ($name === '' || $number === '') {
            throw new ValidationException(['queue' => ['name_and_number_required']]);
        }
        if (!preg_match('/^[0-9]{2,8}$/', $number)) {
            throw new ValidationException(['number' => ['digits_2_to_8']]);
        }
        $strategy = strtolower(trim((string) ($payload['strategy'] ?? $old['strategy'] ?? 'rrmemory')));
        if (!in_array($strategy, self::STRATEGIES, true)) {
            throw new ValidationException(['strategy' => ['invalid']]);
        }
        $join = strtolower(trim((string) ($payload['joinempty'] ?? $old['joinempty'] ?? 'yes')));
        $leave = strtolower(trim((string) ($payload['leavewhenempty'] ?? $old['leavewhenempty'] ?? 'no')));
        if (!in_array($join, self::EMPTY_MODES, true) || !in_array($leave, self::EMPTY_MODES, true)) {
            throw new ValidationException(['joinempty' => ['invalid']]);
        }
        $autopause = strtolower(trim((string) ($payload['autopause'] ?? $old['autopause'] ?? 'no')));
        if (!in_array($autopause, self::AUTOPAUSE, true)) {
            throw new ValidationException(['autopause' => ['invalid']]);
        }
        $hold = strtolower(trim((string) ($payload['announce_holdtime'] ?? $old['announce_holdtime'] ?? 'no')));
        if (!in_array($hold, self::HOLD_ANNOUNCE, true)) {
            throw new ValidationException(['announce_holdtime' => ['invalid']]);
        }
        $position = strtolower(trim((string) ($payload['announce_position'] ?? $old['announce_position'] ?? 'no')));
        if (!in_array($position, self::POSITION_ANNOUNCE, true)) {
            throw new ValidationException(['announce_position' => ['invalid']]);
        }
        $recording = strtolower(trim((string) ($payload['recording'] ?? $old['recording'] ?? 'never')));
        if (!in_array($recording, self::RECORDING, true)) {
            throw new ValidationException(['recording' => ['invalid']]);
        }
        $mohId = $this->optionalId($payload['moh_class_id'] ?? $old['moh_class_id'] ?? null);
        if ($mohId !== null && $this->moh->asteriskClassName($ctx, $mohId) === null) {
            throw new ValidationException(['moh_class_id' => ['unknown']]);
        }
        $announceId = $this->optionalId($payload['announce_prompt_id'] ?? $old['announce_prompt_id'] ?? null);
        $periodicId = $this->optionalId($payload['periodic_announce_prompt_id'] ?? $old['periodic_announce_prompt_id'] ?? null);
        $agentAnnounceId = $this->optionalId($payload['agent_announce_prompt_id'] ?? $old['agent_announce_prompt_id'] ?? null);
        if ($announceId !== null && !$this->prompts->exists($ctx, $announceId)) {
            throw new ValidationException(['announce_prompt_id' => ['unknown']]);
        }
        if ($periodicId !== null && !$this->prompts->exists($ctx, $periodicId)) {
            throw new ValidationException(['periodic_announce_prompt_id' => ['unknown']]);
        }
        if ($agentAnnounceId !== null && !$this->prompts->exists($ctx, $agentAnnounceId)) {
            throw new ValidationException(['agent_announce_prompt_id' => ['unknown']]);
        }
        $cid = trim((string) ($payload['cid_prefix'] ?? $old['cid_prefix'] ?? ''));
        $exit = trim((string) ($payload['exit_key'] ?? $old['exit_key'] ?? ''));
        if ($exit !== '' && preg_match('/^[0-9*#]$/', $exit) !== 1) {
            throw new ValidationException(['exit_key' => ['invalid']]);
        }
        $self = isset($old['id']) ? (string) $old['id'] : null;
        $dests = [];
        foreach (['timeout', 'full', 'empty', 'key'] as $which) {
            $dests[$which] = $this->dest($payload, $old, $ctx, $which, $self);
        }

        $fields = [
            'name' => mb_substr($name, 0, 128),
            'number' => $number,
            'strategy' => $strategy,
            'weight' => $this->bound($payload, $old, 'weight', 0, 0, 10),
            'moh_class_id' => $mohId,
            'ringinuse' => $this->flag($payload, $old, 'ringinuse', false),
            'retry' => $this->bound($payload, $old, 'retry', 5, 0, 60),
            'timeout' => $this->bound($payload, $old, 'timeout', 15, 5, 300),
            'timeoutrestart' => $this->flag($payload, $old, 'timeoutrestart', false),
            'wrapuptime' => $this->bound($payload, $old, 'wrapuptime', 0, 0, 3600),
            'memberdelay' => $this->bound($payload, $old, 'memberdelay', 0, 0, 60),
            'maxlen' => $this->bound($payload, $old, 'maxlen', 0, 0, 1000),
            'joinempty' => $join,
            'leavewhenempty' => $leave,
            'servicelevel' => $this->bound($payload, $old, 'servicelevel', 60, 1, 600),
            'answer' => $this->flag($payload, $old, 'answer', true),
            'ring_instead' => $this->flag($payload, $old, 'ring_instead', false),
            'reportholdtime' => $this->flag($payload, $old, 'reportholdtime', false),
            'recording' => $recording,
            'autopause' => $autopause,
            'autopausebusy' => $this->flag($payload, $old, 'autopausebusy', false),
            'autopauseunavail' => $this->flag($payload, $old, 'autopauseunavail', false),
            'autopausedelay' => $this->bound($payload, $old, 'autopausedelay', 0, 0, 300),
            'penaltymemberslimit' => $this->bound($payload, $old, 'penaltymemberslimit', 0, 0, 100),
            'announce_prompt_id' => $announceId,
            'announce_frequency' => $this->bound($payload, $old, 'announce_frequency', 0, 0, 1200),
            'announce_holdtime' => $hold,
            'announce_position' => $position,
            'announce_position_limit' => $this->bound($payload, $old, 'announce_position_limit', 5, 0, 100),
            'min_announce_frequency' => $this->bound($payload, $old, 'min_announce_frequency', 15, 0, 1200),
            'announce_round_seconds' => $this->bound($payload, $old, 'announce_round_seconds', 0, 0, 60),
            'announce_to_first_user' => $this->flag($payload, $old, 'announce_to_first_user', false),
            'periodic_announce_prompt_id' => $periodicId,
            'periodic_announce_frequency' => $this->bound($payload, $old, 'periodic_announce_frequency', 0, 0, 1200),
            'relative_periodic_announce' => $this->flag($payload, $old, 'relative_periodic_announce', false),
            'random_periodic_announce' => $this->flag($payload, $old, 'random_periodic_announce', false),
            'agent_announce_prompt_id' => $agentAnnounceId,
            'cid_prefix' => $cid === '' ? null : mb_substr($cid, 0, 64),
            'max_wait' => $this->bound($payload, $old, 'max_wait', 0, 0, 7200),
            'exit_key' => $exit === '' ? null : $exit,
            'dest_timeout_type' => $dests['timeout']['type'],
            'dest_timeout_id' => $dests['timeout']['id'],
            'dest_timeout_arg' => $dests['timeout']['arg'],
            'dest_full_type' => $dests['full']['type'],
            'dest_full_id' => $dests['full']['id'],
            'dest_full_arg' => $dests['full']['arg'],
            'dest_empty_type' => $dests['empty']['type'],
            'dest_empty_id' => $dests['empty']['id'],
            'dest_empty_arg' => $dests['empty']['arg'],
            'dest_key_type' => $dests['key']['type'],
            'dest_key_id' => $dests['key']['id'],
            'dest_key_arg' => $dests['key']['arg'],
            'penalty_wait' => $this->bound($payload, $old, 'penalty_wait', 0, 0, 3600),
            'penalty_min' => $this->bound($payload, $old, 'penalty_min', 0, 0, 100),
            'enabled' => $this->flag($payload, $old, 'enabled', true),
        ];

        $members = $this->normalizeMembers($payload['members'] ?? $old['members'] ?? [], $ctx);
        $this->assertSupervisorCap($ctx, (string) ($old['id'] ?? ''), $members);

        return [$fields, $members];
    }

    /**
     * @param list<array{extension_id: string, desk: string}> $members
     */
    private function assertSupervisorCap(TenantContext $ctx, string $ignoreQueueId, array $members): void
    {
        [$currentIds, $max] = $this->supervisorSeatState($ctx);
        [$ids] = $this->supervisorSeatState($ctx, $ignoreQueueId);
        foreach ($members as $member) {
            if (self::deskSupervises((string) ($member['desk'] ?? 'agent'))) {
                $eid = (string) ($member['extension_id'] ?? '');
                if ($eid !== '') {
                    $ids[$eid] = true;
                }
            }
        }
        if (count($ids) > $max) {
            throw new ValidationException([
                'members' => ['supervisor_cap'],
                'supervisor_seats' => [(string) count($currentIds), (string) $max],
            ]);
        }
    }

    /** @return array{used: int, max: int} */
    private function seatUsage(TenantContext $ctx): array
    {
        [$ids, $max] = $this->supervisorSeatState($ctx);

        return ['used' => count($ids), 'max' => $max];
    }

    /**
     * @return array{0: array<string, true>, 1: int}
     */
    private function supervisorSeatState(TenantContext $ctx, string $ignoreQueueId = ''): array
    {
        $ids = [];
        try {
            foreach ($this->factory->tenant('queue_members', $ctx)->all() as $row) {
                if ($ignoreQueueId !== '' && (string) ($row['queue_id'] ?? '') === $ignoreQueueId) {
                    continue;
                }
                if (self::deskSupervises((string) ($row['desk'] ?? 'agent'))) {
                    $eid = (string) ($row['extension_id'] ?? '');
                    if ($eid !== '') {
                        $ids[$eid] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }
        $max = (int) ($this->tenants->license($ctx->tenantId())['max_supervisors'] ?? TenantSip::DEFAULT_MAX_SUPERVISORS);
        if ($max < 1) {
            $max = TenantSip::DEFAULT_MAX_SUPERVISORS;
        }

        return [$ids, $max];
    }

    /**
     * @param mixed $raw
     * @return list<array{extension_id: string, mode: string, desk: string, penalty: int, paused: int, member_name: ?string, logged_in: int}>
     */
    private function normalizeMembers(mixed $raw, TenantContext $ctx): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $eid = trim((string) ($row['extension_id'] ?? ''));
            if ($eid === '' || isset($seen[$eid])) {
                continue;
            }
            $ext = $this->extensions->findInCurrentTenant($eid);
            if ($ext === null) {
                throw new ValidationException(['members' => ['unknown_extension']]);
            }
            $mode = strtolower(trim((string) ($row['mode'] ?? 'static')));
            if ($mode !== 'static' && $mode !== 'dynamic') {
                throw new ValidationException(['members' => ['invalid_mode']]);
            }
            $seen[$eid] = true;
            $name = trim((string) ($row['member_name'] ?? $ext['display_name']));
            $ring = strtolower(trim((string) ($row['member_ringinuse'] ?? 'inherit')));
            if (!in_array($ring, ['inherit', 'yes', 'no'], true)) {
                throw new ValidationException(['members' => ['invalid_ringinuse']]);
            }
            $desk = self::normalizeDesk((string) ($row['desk'] ?? 'agent'));
            $out[] = [
                'extension_id' => $eid,
                'mode' => $mode,
                'desk' => $desk,
                'penalty' => max(0, min(100, (int) ($row['penalty'] ?? 0))),
                'paused' => !empty($row['paused']) ? 1 : 0,
                'member_name' => $name === '' ? null : mb_substr($name, 0, 128),
                'logged_in' => $mode === 'dynamic' && !empty($row['logged_in']) ? 1 : 0,
                'member_ringinuse' => $ring,
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $members
     */
    private function replaceMembers(TenantContext $ctx, string $queueId, array $members): void
    {
        $existing = $this->factory->tenant('queue_members', $ctx)->where(['queue_id' => $queueId]);
        $keep = [];
        foreach ($members as $member) {
            $keep[$member['extension_id']] = true;
            $found = null;
            foreach ($existing as $row) {
                if ((string) $row['extension_id'] === $member['extension_id']) {
                    $found = $row;
                    break;
                }
            }
            $data = [
                'queue_id' => $queueId,
                'extension_id' => $member['extension_id'],
                'mode' => $member['mode'],
                'desk' => self::normalizeDesk((string) ($member['desk'] ?? 'agent')),
                'penalty' => $member['penalty'],
                'paused' => $member['paused'],
                'member_name' => $member['member_name'],
                'member_ringinuse' => $member['member_ringinuse'],
                'logged_in' => $member['mode'] === 'static' ? 1 : $member['logged_in'],
            ];
            if ($found === null) {
                $this->factory->tenant('queue_members', $ctx)->insert($data);
            } else {
                $this->factory->tenant('queue_members', $ctx)->update((string) $found['id'], $data);
            }
        }
        foreach ($existing as $row) {
            if (!isset($keep[(string) $row['extension_id']])) {
                $this->factory->tenant('queue_members', $ctx)->delete((string) $row['id']);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function memberRows(TenantContext $ctx, string $queueId): array
    {
        $labels = [];
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] === $ctx->tenantId()) {
                $labels[(string) $hint['id']] = $hint;
            }
        }
        $out = [];
        foreach ($this->factory->tenant('queue_members', $ctx)->filter([['queue_id', '=', $queueId]], 'penalty') as $row) {
            $hint = $labels[(string) $row['extension_id']] ?? null;
            $out[] = [
                'id' => (string) $row['id'],
                'extension_id' => (string) $row['extension_id'],
                'number' => $hint['number'] ?? '',
                'display_name' => (string) ($row['member_name'] ?: ($hint['display_name'] ?? '')),
                'mode' => (string) $row['mode'],
                'desk' => self::normalizeDesk((string) ($row['desk'] ?? 'agent')),
                'penalty' => (int) $row['penalty'],
                'paused' => !empty($row['paused']),
                'paused_reason' => $row['paused_reason'],
                'logged_in' => !empty($row['logged_in']) || (string) $row['mode'] === 'static',
                'member_name' => $row['member_name'],
                'member_ringinuse' => (string) ($row['member_ringinuse'] ?? 'inherit'),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row, TenantContext $ctx): array
    {
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $row['asterisk_name'] = $slug === '' ? (string) $row['number'] : EndpointName::queueName($slug, (string) $row['number']);
        $row['members'] = $this->memberRows($ctx, (string) $row['id']);
        foreach (['timeout', 'full', 'empty', 'key'] as $which) {
            $ref = new DestinationRef(
                (string) ($row['dest_' . $which . '_type'] ?? 'hangup'),
                isset($row['dest_' . $which . '_id']) && is_string($row['dest_' . $which . '_id']) ? $row['dest_' . $which . '_id'] : null,
                isset($row['dest_' . $which . '_arg']) && is_string($row['dest_' . $which . '_arg']) ? $row['dest_' . $which . '_arg'] : null,
            );
            $row['dest_' . $which . '_label'] = $this->destinations->labelFor($ctx, $ref);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requirePublic(TenantContext $ctx, string $id): array
    {
        return $this->publicRow($this->requireRow($ctx, $id), $ctx);
    }

    /** @return array<string, mixed> */
    private function requireRow(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('queues', $ctx)->find($id)
            ?? throw new NotFoundException('Queue not found');
    }

    /** @return array<string, mixed> */
    private function requireMember(TenantContext $ctx, string $queueId, string $extensionId): array
    {
        $this->requireRow($ctx, $queueId);
        $rows = $this->factory->tenant('queue_members', $ctx)->where([
            'queue_id' => $queueId,
            'extension_id' => $extensionId,
        ]);
        if ($rows === []) {
            throw new ValidationException(['member' => ['not_assigned']]);
        }

        return $rows[0];
    }

    private function openPauseSession(TenantContext $ctx, string $queueId, string $extensionId, string $reason): void
    {
        try {
            $this->closePauseSession($ctx, $queueId, $extensionId);
            [$source, $actorId] = $this->pauseActor($ctx, $extensionId);
            $this->factory->tenant('queue_pause_sessions', $ctx)->insert([
                'queue_id' => $queueId,
                'extension_id' => $extensionId,
                'reason' => $reason,
                'source' => $source,
                'actor_id' => $actorId,
                'started_at' => gmdate('Y-m-d H:i:s'),
                'ended_at' => null,
            ]);
        } catch (\Throwable) {
            // Pause still applies. Reports catch up after migrate.
        }
    }

    private function closePauseSession(TenantContext $ctx, string $queueId, string $extensionId): void
    {
        try {
            $now = gmdate('Y-m-d H:i:s');
            foreach ($this->factory->tenant('queue_pause_sessions', $ctx)->where([
                'queue_id' => $queueId,
                'extension_id' => $extensionId,
            ]) as $row) {
                if (($row['ended_at'] ?? null) === null || $row['ended_at'] === '') {
                    $this->factory->tenant('queue_pause_sessions', $ctx)->update((string) $row['id'], ['ended_at' => $now]);
                }
            }
        } catch (\Throwable) {
            // Same as open - membership change is the source of truth.
        }
    }

    private function recordMemberFact(TenantContext $ctx, string $queueId, string $extensionId, string $kind, ?string $reason): void
    {
        try {
            $queue = $this->requirePublic($ctx, $queueId);
            $this->factory->tenant('queue_member_facts', $ctx)->insert([
                'queue_id' => $queueId,
                'queue_name' => mb_substr((string) ($queue['asterisk_name'] ?? $queue['name'] ?? ''), 0, 64),
                'extension_id' => $extensionId,
                'interface' => '',
                'kind' => $kind,
                'reason' => $reason,
                'occurred_at' => gmdate('Y-m-d H:i:s'),
                'idempotency_key' => Ulid::generate(),
            ]);
        } catch (\Throwable) {
            // Event log is best-effort; the session row is the KPI source.
        }
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function pauseActor(TenantContext $ctx, string $extensionId): array
    {
        try {
            $identity = $this->session->requireIdentity();
            $mine = $this->extensionIdForUser($ctx, $identity->id);
            $source = ($mine !== null && $mine === $extensionId) ? 'self' : 'supervisor';

            return [$source, $identity->id];
        } catch (\Throwable) {
            return ['system', null];
        }
    }

    private function reasonOrFail(TenantContext $ctx, string $code): string
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            $code = 'other';
        }
        $this->seedReasons($ctx);
        $rows = $this->factory->tenant('queue_pause_reasons', $ctx)->where(['code' => $code]);
        if ($rows === []) {
            throw new ValidationException(['reason' => ['unknown']]);
        }

        return $code;
    }

    private function seedReasons(TenantContext $ctx): void
    {
        if (!$this->tenants->exists((string) $ctx->tenantId())) {
            return;
        }
        $table = $this->factory->tenant('queue_pause_reasons', $ctx);
        if ($table->filter([], 'id', 'ASC', 1) !== []) {
            return;
        }
        foreach (self::DEFAULT_REASONS as $reason) {
            $table->insert($reason);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array{type: string, id: ?string, arg: ?string}
     */
    private function dest(array $payload, array $old, TenantContext $ctx, string $which, ?string $self): array
    {
        $type = trim((string) ($payload['dest_' . $which . '_type'] ?? $old['dest_' . $which . '_type'] ?? 'hangup'));
        $id = $this->optionalId($payload['dest_' . $which . '_id'] ?? $old['dest_' . $which . '_id'] ?? null);
        $argRaw = $payload['dest_' . $which . '_arg'] ?? $old['dest_' . $which . '_arg'] ?? null;
        $arg = is_string($argRaw) && $argRaw !== '' ? $argRaw : null;
        if ($type === '') {
            $type = 'hangup';
        }
        $ref = new DestinationRef($type, $id, $arg);
        if (!$this->destinations->exists($ctx, $ref)) {
            throw new ValidationException(['dest_' . $which => ['unknown_or_cross_tenant']]);
        }
        if ($ref->type === 'queue' && $self !== null && $ref->id === $self) {
            throw new ValidationException(['dest_' . $which => ['self_reference']]);
        }

        return ['type' => $ref->type, 'id' => $ref->id, 'arg' => $ref->arg];
    }

    /** @param array<string, mixed> $member */
    private function amiMember(string $action, TenantContext $ctx, string $queueId, array $member, bool $paused, string $reason = ''): void
    {
        if (!self::deskTakesCalls((string) ($member['desk'] ?? 'agent')) && $action !== 'QueueRemove') {
            return;
        }
        $queue = $this->requirePublic($ctx, $queueId);
        $iface = $this->interfaceFor($ctx, (string) $member['extension_id']);
        if ($iface === null) {
            return;
        }
        $fields = [
            'Queue' => (string) $queue['asterisk_name'],
            'Interface' => $iface['interface'],
        ];
        if ($action === 'QueueAdd') {
            $fields['Penalty'] = (string) ((int) ($member['penalty'] ?? 0));
            $fields['Paused'] = !empty($member['paused']) ? 'true' : 'false';
            $fields['MemberName'] = (string) ($member['member_name'] ?? $iface['name']);
            if ($iface['state'] !== '') {
                $fields['StateInterface'] = $iface['state'];
            }
        } elseif ($action === 'QueuePause') {
            $fields['Paused'] = $paused ? 'true' : 'false';
            if ($reason !== '') {
                $fields['Reason'] = $reason;
            }
        } elseif ($action === 'QueuePenalty') {
            $fields['Penalty'] = (string) ((int) ($member['penalty'] ?? 0));
        }
        $this->ami->queueAction($action, $fields);
    }

    /**
     * @return array{interface: string, state: string, name: string}|null
     */
    private function interfaceFor(TenantContext $ctx, string $extensionId): ?array
    {
        $ext = null;
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === $extensionId && (string) $hint['tenant_id'] === $ctx->tenantId()) {
                $ext = $hint;
                break;
            }
        }
        if ($ext === null) {
            return null;
        }
        $slug = (string) $ext['tenant_slug'];
        $number = (string) $ext['number'];

        return [
            // queue-agent: hang up on DND without Answer() so ringall is not stolen.
            'interface' => 'Local/' . $number . '@' . EndpointName::queueAgent($slug) . '/n',
            'state' => EndpointName::queueMemberState($slug, $number),
            'name' => (string) $ext['display_name'],
        ];
    }

    /**
     * QueueRemove every known historical Local/{ext}@… interface for this agent.
     * Interface format changed (from-internal → queue-agent, ±/n); persistentmembers
     * kept duplicates across Asterisk restarts.
     *
     * @param bool $includeCurrent also remove the canonical interface (logout / full reset)
     */
    private function purgeLegacyMemberInterfaces(
        TenantContext $ctx,
        string $queueId,
        string $extensionId,
        bool $includeCurrent = false,
    ): void {
        $iface = $this->interfaceFor($ctx, $extensionId);
        if ($iface === null) {
            return;
        }
        $slug = null;
        $number = null;
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === $extensionId && (string) $hint['tenant_id'] === $ctx->tenantId()) {
                $slug = (string) $hint['tenant_slug'];
                $number = (string) $hint['number'];
                break;
            }
        }
        if ($slug === null || $number === null || preg_match('/^[0-9]{2,8}$/', $number) !== 1) {
            return;
        }
        $queue = $this->requirePublic($ctx, $queueId);
        $queueName = (string) $queue['asterisk_name'];
        $current = $iface['interface'];
        foreach ($this->historicalMemberInterfaces($slug, $number) as $old) {
            if (!$includeCurrent && $old === $current) {
                continue;
            }
            try {
                $this->ami->queueAction('QueueRemove', [
                    'Queue' => $queueName,
                    'Interface' => $old,
                ]);
            } catch (\Throwable) {
                // Missing interface is fine.
            }
        }
    }

    /**
     * Every Local interface string we have ever QueueAdd'd for an extension.
     *
     * @return list<string>
     */
    private function historicalMemberInterfaces(string $slug, string $number): array
    {
        $fromInternal = EndpointName::fromInternal($slug);
        $queueAgent = EndpointName::queueAgent($slug);

        return array_values(array_unique([
            'Local/' . $number . '@' . $fromInternal,
            'Local/' . $number . '@' . $fromInternal . '/n',
            'Local/' . $number . '@' . $queueAgent,
            'Local/' . $number . '@' . $queueAgent . '/n',
        ]));
    }

    private function optionalId(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $old */
    private function bound(array $payload, array $old, string $key, int $default, int $min, int $max): int
    {
        $value = (int) ($payload[$key] ?? $old[$key] ?? $default);

        return max($min, min($max, $value));
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $old */
    private function flag(array $payload, array $old, string $key, bool $default): int
    {
        if (array_key_exists($key, $payload)) {
            return !empty($payload[$key]) ? 1 : 0;
        }
        if (array_key_exists($key, $old)) {
            return !empty($old[$key]) ? 1 : 0;
        }

        return $default ? 1 : 0;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
