<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Port;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/** Supervisor waiting-list reorder / force-assign (AMI Redirect). */
interface CallerControl
{
    /**
     * @param list<string> $uniqueids New wait order; first = highest priority (front of queue)
     */
    public function reorder(TenantContext $context, string $queueId, array $uniqueids): void;

    public function assign(TenantContext $context, string $queueId, string $uniqueid, string $extensionId): void;
}
