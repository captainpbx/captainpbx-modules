<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Events;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Queue\QueueMembership;
use CaptainPbx\Modules\Queues\Service\QueueService;

/**
 * Phone *45 login toggle and *47 pause toggle → QueueMembership (same path as portal).
 * Dest empty or "0" = every membership for the calling extension; else queue number.
 */
final class QueueFeatureCodeConsumer implements DomainEventConsumer
{
    private const ACTIONS = ['queue_login', 'queue_logout', 'queue_pause', 'queue_unpause'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly QueueMembership $membership,
        private readonly AppLogger $log,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'feature.code') {
            return;
        }
        $action = (string) ($event->payload['action'] ?? '');
        if (!in_array($action, self::ACTIONS, true)) {
            return;
        }
        $number = trim((string) ($event->payload['exten'] ?? ''));
        if ($number === '' || preg_match('/^[0-9]{2,8}$/', $number) !== 1) {
            return;
        }
        $dest = trim((string) ($event->payload['dest'] ?? ''));
        if ($dest === '') {
            $dest = '0';
        }
        if (preg_match('/^[0-9]{1,8}$/', $dest) !== 1) {
            return;
        }
        $ctx = TenantContext::forTenant($event->tenantId);
        $ext = $this->findExtension($ctx, $number);
        if ($ext === null) {
            return;
        }
        $extensionId = (string) $ext['id'];
        $queueIds = $this->resolveQueues($ctx, $extensionId, $dest);
        if ($queueIds === []) {
            return;
        }
        try {
            match ($action) {
                'queue_login' => $this->toggleLogin($ctx, $queueIds, $extensionId),
                'queue_logout' => $this->applyAll($queueIds, fn (string $queueId) => $this->safeLogout($ctx, $queueId, $extensionId)),
                'queue_pause' => $this->togglePause($ctx, $queueIds, $extensionId),
                'queue_unpause' => $this->applyAll($queueIds, fn (string $queueId) => $this->membership->unpause($ctx, $queueId, $extensionId)),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->log->error('Queues', 'feature.code', $action . ' failed: ' . $e->getMessage());
        }
    }

    /**
     * @param list<string> $queueIds
     */
    private function toggleLogin(TenantContext $ctx, array $queueIds, string $extensionId): void
    {
        $dynamic = [];
        $allIn = true;
        foreach ($queueIds as $queueId) {
            $row = $this->memberRow($ctx, $queueId, $extensionId);
            if ($row === null || (string) ($row['mode'] ?? '') !== 'dynamic') {
                continue;
            }
            $in = (int) ($row['logged_in'] ?? 0) === 1;
            $dynamic[] = $queueId;
            if (!$in) {
                $allIn = false;
            }
        }
        foreach ($dynamic as $queueId) {
            if ($allIn) {
                $this->safeLogout($ctx, $queueId, $extensionId);
            } else {
                $this->membership->login($ctx, $queueId, $extensionId);
            }
        }
    }

    /**
     * @param list<string> $queueIds
     */
    private function togglePause(TenantContext $ctx, array $queueIds, string $extensionId): void
    {
        // Unpause when any selected membership is paused (including after Asterisk autopause
        // has been synced into MariaDB). Only pause when every selected membership is ready.
        $anyPaused = false;
        foreach ($queueIds as $queueId) {
            $row = $this->memberRow($ctx, $queueId, $extensionId);
            if ($row !== null && (int) ($row['paused'] ?? 0) === 1) {
                $anyPaused = true;
                break;
            }
        }
        foreach ($queueIds as $queueId) {
            try {
                if ($anyPaused) {
                    $this->membership->unpause($ctx, $queueId, $extensionId);
                } else {
                    $this->membership->pause($ctx, $queueId, $extensionId, 'break');
                }
            } catch (\Throwable $e) {
                $this->log->error(
                    'Queues',
                    'feature.code',
                    ($anyPaused ? 'queue_unpause' : 'queue_pause') . ' failed for ' . $queueId . ': ' . $e->getMessage(),
                );
            }
        }
    }

    /**
     * @param list<string> $queueIds
     * @param callable(string):void $fn
     */
    private function applyAll(array $queueIds, callable $fn): void
    {
        foreach ($queueIds as $queueId) {
            $fn($queueId);
        }
    }

    /** @return array<string, mixed>|null */
    private function memberRow(TenantContext $ctx, string $queueId, string $extensionId): ?array
    {
        foreach ($this->factory->tenant('queue_members', $ctx)->where([
            'queue_id' => $queueId,
            'extension_id' => $extensionId,
        ]) as $row) {
            return $row;
        }

        return null;
    }

    private function safeLogout(TenantContext $ctx, string $queueId, string $extensionId): void
    {
        try {
            $this->membership->logout($ctx, $queueId, $extensionId);
        } catch (\Throwable) {
            // Static members cannot log out - ignore when *45 toggles every queue.
        }
    }

    /**
     * @return list<string>
     */
    private function resolveQueues(TenantContext $ctx, string $extensionId, string $dest): array
    {
        if ($dest === '0') {
            $out = [];
            foreach ($this->factory->tenant('queue_members', $ctx)->where(['extension_id' => $extensionId]) as $row) {
                $desk = QueueService::normalizeDesk((string) ($row['desk'] ?? 'agent'));
                if (!QueueService::deskTakesCalls($desk)) {
                    continue;
                }
                $out[] = (string) $row['queue_id'];
            }

            return $out;
        }
        $queue = $this->findQueueByNumber($ctx, $dest);
        if ($queue === null) {
            return [];
        }
        $queueId = (string) $queue['id'];
        foreach ($this->factory->tenant('queue_members', $ctx)->where([
            'extension_id' => $extensionId,
            'queue_id' => $queueId,
        ]) as $row) {
            $desk = QueueService::normalizeDesk((string) ($row['desk'] ?? 'agent'));
            if (!QueueService::deskTakesCalls($desk)) {
                return [];
            }

            return [$queueId];
        }

        return [];
    }

    /** @return array<string, mixed>|null */
    private function findExtension(TenantContext $ctx, string $number): ?array
    {
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number]) as $row) {
            return $row;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findQueueByNumber(TenantContext $ctx, string $number): ?array
    {
        foreach ($this->factory->tenant('queues', $ctx)->where(['number' => $number]) as $row) {
            return $row;
        }

        return null;
    }
}
