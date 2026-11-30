<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\AmiEventLane;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\CaptainCore\Queue\QueueLiveState;
use CaptainPbx\Modules\Queues\Config\QueueDialplanProvider;
use CaptainPbx\Tests\Support\ApiTestCase;

final class QueueTimeoutFactTest extends ApiTestCase
{
    public function testTimeoutLeaveAndOverflowUserEventAreAbandoned(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('to-lab', 'Sales');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'to-1',
            'Linkedid' => 'to-1',
            'CallerIDNum' => '5550100',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('10:00:00'), $queueStream);
        $bus->publish('QueueCallerLeave', [
            'Queue' => $queueName,
            'Uniqueid' => 'to-1',
            'Linkedid' => 'to-1',
            'CallerIDNum' => '5550100',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('10:00:30'), $queueStream);
        $bus->publish('UserEvent', [
            'UserEvent' => 'CaptainQueueOverflow',
            'Reason' => 'timeout',
            'Queue' => $queueName,
            'Tenant' => 'to-lab',
            'Uniqueid' => 'to-1',
            'Linkedid' => 'to-1',
            'Caller' => '5550100',
        ], self::at('10:00:30'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $facts = static::getContainer()->get(RecordsFactory::class)
            ->tenant('queue_call_facts', TenantContext::forTenant($tid))
            ->where(['uniqueid' => 'to-1']);
        self::assertCount(1, $facts);
        self::assertSame('timeout', $facts[0]['disposition']);
        self::assertSame(30, (int) $facts[0]['wait_seconds']);

        $report = $this->api('GET', '/api/v1/queue-reports/performance?' . self::reportRange());
        self::assertResponseIsSuccessful();
        self::assertSame(1, $report['kpis']['abandoned'] ?? null);
        self::assertSame(0, $report['kpis']['overflow'] ?? null);
        $calls = is_array($report['calls'] ?? null) ? $report['calls'] : [];
        self::assertSame('timeout', $calls[0]['disposition'] ?? null);

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        self::assertSame(1, (int) ($live['abandoned_today'] ?? 0));
        self::assertSame(0, (int) ($live['waiting'] ?? -1));
    }

    public function testTimeoutLeaveWithoutOverflowEventIsAbandoned(): void
    {
        [$tid, $queueName] = $this->seedQueue('lv-lab', 'After hours');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'lv-1',
            'Linkedid' => 'lv-1',
            'CallerIDNum' => '5550199',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('13:00:00'), $queueStream);
        $bus->publish('QueueCallerLeave', [
            'Queue' => $queueName,
            'Uniqueid' => 'lv-1',
            'Linkedid' => 'lv-1',
            'CallerIDNum' => '5550199',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('13:00:45'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $facts = static::getContainer()->get(RecordsFactory::class)
            ->tenant('queue_call_facts', TenantContext::forTenant($tid))
            ->where(['uniqueid' => 'lv-1']);
        self::assertSame('abandoned', $facts[0]['disposition'] ?? null);
        self::assertSame(45, (int) ($facts[0]['wait_seconds'] ?? 0));

        $report = $this->api('GET', '/api/v1/queue-reports/performance?' . self::reportRange());
        self::assertResponseIsSuccessful();
        self::assertSame(1, $report['kpis']['abandoned'] ?? null);
    }

    public function testHangupStaysAbandonedWhenLeaveFollows(): void
    {
        [$tid, $queueName] = $this->seedQueue('ab-lab', 'Support');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'ab-1',
            'Linkedid' => 'ab-1',
            'CallerIDNum' => '5550101',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('11:00:00'), $queueStream);
        $bus->publish('QueueCallerAbandon', [
            'Queue' => $queueName,
            'Uniqueid' => 'ab-1',
            'Linkedid' => 'ab-1',
            'CallerIDNum' => '5550101',
            'HoldTime' => '12',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('11:00:12'), $queueStream);
        $bus->publish('QueueCallerLeave', [
            'Queue' => $queueName,
            'Uniqueid' => 'ab-1',
            'Linkedid' => 'ab-1',
            'CallerIDNum' => '5550101',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('11:00:12'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $facts = static::getContainer()->get(RecordsFactory::class)
            ->tenant('queue_call_facts', TenantContext::forTenant($tid))
            ->where(['uniqueid' => 'ab-1']);
        self::assertSame('abandoned', $facts[0]['disposition'] ?? null);
    }

    public function testAnswerIsNotClobberedByLeave(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('an-lab', 'Billing');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'an-1',
            'Linkedid' => 'an-1',
            'CallerIDNum' => '5550102',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        $bus->publish('QueueCallerLeave', [
            'Queue' => $queueName,
            'Uniqueid' => 'an-1',
            'Linkedid' => 'an-1',
            'CallerIDNum' => '5550102',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:04'), $queueStream);
        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'an-1',
            'Linkedid' => 'an-1',
            'Interface' => 'Local/1001@an-lab-from-internal',
            'HoldTime' => '4',
            'AccountCode' => $tid,
        ], self::at('12:00:04'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $facts = static::getContainer()->get(RecordsFactory::class)
            ->tenant('queue_call_facts', TenantContext::forTenant($tid))
            ->where(['uniqueid' => 'an-1']);
        self::assertSame('answered', $facts[0]['disposition'] ?? null);

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        self::assertSame(1, (int) ($live['talking'] ?? 0));
        self::assertSame(0, (int) ($live['waiting'] ?? -1));
        $active = is_array($live['active'] ?? null) ? $live['active'] : [];
        self::assertCount(1, $active);
        self::assertSame('5550102', $active[0]['caller'] ?? null);
        self::assertSame('1001', $active[0]['agent_number'] ?? null);
    }

    public function testAgentConnectRecoversCallerWhenUniqueidIsMemberLeg(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('an-cid', 'CID');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-1',
            'Linkedid' => 'link-1',
            'CallerIDNum' => '02079460099',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        // AgentConnect Uniqueid is often the member Local leg, not the join Uniqueid.
        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'agent-leg-9',
            'Linkedid' => 'link-1',
            'Interface' => 'Local/1001@an-cid-from-internal/n',
            'ConnectedLineNum' => '02079460099',
            'HoldTime' => '3',
            'AccountCode' => $tid,
        ], self::at('12:00:03'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $active = is_array($live['active'] ?? null) ? $live['active'] : [];
        self::assertCount(1, $active);
        self::assertSame('02079460099', $active[0]['caller'] ?? null);
        self::assertSame('1001', $active[0]['agent_number'] ?? null);
        self::assertSame(0, (int) ($live['waiting'] ?? -1));
    }

    public function testAgentConnectPrefersConnectedLineWhenCidIsAgentExtension(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('an-cid2', 'CID2');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-2',
            'Linkedid' => 'link-2',
            'CallerIDNum' => '02079460088',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'agent-leg-2',
            'Linkedid' => 'link-2',
            'Interface' => 'Local/1001@an-cid2-queue-agent/n',
            'CallerIDNum' => '1001',
            'ConnectedLineNum' => '02079460088',
            'HoldTime' => '2',
            'AccountCode' => $tid,
        ], self::at('12:00:02'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $active = is_array($live['active'] ?? null) ? $live['active'] : [];
        self::assertCount(1, $active);
        self::assertSame('02079460088', $active[0]['caller'] ?? null);
        self::assertSame('1001', $active[0]['agent_number'] ?? null);
    }

    public function testConnectAfterLeaveDoesNotStealRemainingWaiter(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('two-wait', 'Two');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-a',
            'Linkedid' => 'link-a',
            'CallerIDNum' => '5551001',
            'CallerIDName' => 'Alice',
            'Channel' => 'PJSIP/trunk-a',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-b',
            'Linkedid' => 'link-b',
            'CallerIDNum' => '5551002',
            'CallerIDName' => 'Bob',
            'Channel' => 'PJSIP/trunk-b',
            'Position' => '2',
            'AccountCode' => $tid,
        ], self::at('12:00:01'), $queueStream);
        // Answer path: Leave removes A, then Connect arrives with member-leg Uniqueid.
        $bus->publish('QueueCallerLeave', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-a',
            'Linkedid' => 'link-a',
            'CallerIDNum' => '5551001',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:05'), $queueStream);
        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'agent-leg-a',
            'Linkedid' => 'link-a',
            'Interface' => 'Local/1001@two-wait-from-internal/n',
            'ConnectedLineNum' => '5551001',
            'HoldTime' => '5',
            'AccountCode' => $tid,
        ], self::at('12:00:05'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $callers = is_array($live['callers'] ?? null) ? $live['callers'] : [];
        $active = is_array($live['active'] ?? null) ? $live['active'] : [];
        self::assertSame(1, (int) ($live['waiting'] ?? -1));
        self::assertCount(1, $callers);
        self::assertSame('caller-b', $callers[0]['uniqueid'] ?? null);
        self::assertSame('5551002', $callers[0]['caller'] ?? null);
        self::assertCount(1, $active);
        self::assertSame('5551001', $active[0]['caller'] ?? null);
    }

    public function testAgentCalledStashesOfferSoConnectRecoversCaller(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('an-ring', 'Ring');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-r',
            'Linkedid' => 'link-r',
            'CallerIDNum' => '02079460077',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        $bus->publish('AgentCalled', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-r',
            'Linkedid' => 'link-r',
            'Interface' => 'Local/1001@an-ring-queue-agent/n',
            'CallerIDNum' => '02079460077',
            'AccountCode' => $tid,
        ], self::at('12:00:01'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();
        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $offers = is_array($live['offers'] ?? null) ? $live['offers'] : [];
        self::assertSame('02079460077', $offers['1001']['caller'] ?? null);

        // Connect with placeholder CID and member-leg Uniqueid - recover via offer + waiting.
        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'agent-leg-r',
            'Linkedid' => 'link-r',
            'Interface' => 'Local/1001@an-ring-queue-agent/n',
            'CallerIDNum' => '<unknown>',
            'HoldTime' => '3',
            'AccountCode' => $tid,
        ], self::at('12:00:03'), $queueStream);

        static::getContainer()->get(EventManager::class)->runOnce();

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $active = is_array($live['active'] ?? null) ? $live['active'] : [];
        self::assertCount(1, $active);
        self::assertSame('02079460077', $active[0]['caller'] ?? null);
        self::assertSame('1001', $active[0]['agent_number'] ?? null);
        self::assertArrayNotHasKey('1001', is_array($live['offers'] ?? null) ? $live['offers'] : []);
    }

    public function testRingallConnectClearsSiblingOffers(): void
    {
        [$tid, $queueName, $queueId] = $this->seedQueue('an-ringall', 'RingAll');
        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $queueStream = AmiEventLane::STREAM_QUEUE;

        $bus->publish('QueueCallerJoin', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-ra',
            'Linkedid' => 'link-ra',
            'CallerIDNum' => '1005',
            'Position' => '1',
            'AccountCode' => $tid,
        ], self::at('12:00:00'), $queueStream);
        foreach (['1001', '1002', '1004'] as $ext) {
            $bus->publish('AgentCalled', [
                'Queue' => $queueName,
                'Uniqueid' => 'caller-ra',
                'Linkedid' => 'link-ra',
                'Interface' => 'Local/' . $ext . '@an-ringall-queue-agent/n',
                'CallerIDNum' => '1005',
                'AccountCode' => $tid,
            ], self::at('12:00:01'), $queueStream);
        }
        static::getContainer()->get(EventManager::class)->runOnce();
        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $offers = is_array($live['offers'] ?? null) ? $live['offers'] : [];
        self::assertSame('1005', $offers['1004']['caller'] ?? null);

        $bus->publish('AgentConnect', [
            'Queue' => $queueName,
            'Uniqueid' => 'caller-ra',
            'Linkedid' => 'link-ra',
            'Interface' => 'Local/1002@an-ringall-queue-agent/n',
            'CallerIDNum' => '1005',
            'HoldTime' => '3',
            'AccountCode' => $tid,
        ], self::at('12:00:04'), $queueStream);
        static::getContainer()->get(EventManager::class)->runOnce();

        $live = static::getContainer()->get(QueueLiveState::class)->get($tid, $queueId);
        $offers = is_array($live['offers'] ?? null) ? $live['offers'] : [];
        // stdClass empty map from foldLive also means no offers.
        if (!is_array($live['offers'] ?? null) && is_object($live['offers'] ?? null)) {
            $offers = (array) $live['offers'];
        }
        self::assertSame([], $offers);
        self::assertCount(1, is_array($live['active'] ?? null) ? $live['active'] : []);
    }

    public function testDialplanEmitsOverflowUserEventOnTimeout(): void
    {
        $this->seedQueue('dp-lab', 'Overflow');
        $frags = static::getContainer()->get(QueueDialplanProvider::class)->fragments();
        $contents = '';
        foreach ($frags as $frag) {
            $contents .= $frag->contents;
        }
        self::assertStringContainsString('UserEvent(CaptainQueueOverflow,Reason: timeout,Queue: dp-lab-600', $contents);
        self::assertStringContainsString('GotoIf($["${QUEUESTATUS}" = "TIMEOUT"]?qtimeout)', $contents);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function seedQueue(string $slug, string $name): array
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => $name . ' Co', 'slug' => $slug], [], $csrf);
        $tid = (string) $tenant['tenant']['id'];
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tid], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $created = $this->api('POST', '/api/v1/queues', [
            'name' => $name,
            'number' => '600',
            'max_wait' => 30,
            'dest_timeout_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $queueId = (string) ($created['queue']['id'] ?? '');
        $queueName = (string) ($created['queue']['asterisk_name'] ?? $slug . '-600');

        return [$tid, $queueName, $queueId];
    }

    private static ?int $base = null;

    /**
     * Event time a few minutes ago, keeping the minute:second offsets of the old fixed times.
     * Live queue state ignores events older than 15 minutes, so fixed dates go stale.
     */
    private static function at(string $hms): string
    {
        self::$base ??= time() - 600;
        [, $m, $sec] = array_map('intval', explode(':', $hms));

        return gmdate('Y-m-d H:i:s', self::$base + $m * 60 + $sec);
    }

    private static function reportRange(): string
    {
        self::$base ??= time() - 600;

        return 'from=' . gmdate('Y-m-d', self::$base - 86400) . ' 00:00:00.000000&to=' . gmdate('Y-m-d', self::$base + 86400) . ' 23:59:59.000000';
    }
}
