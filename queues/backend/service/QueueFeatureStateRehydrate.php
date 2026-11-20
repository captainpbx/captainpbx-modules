<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

use CaptainPbx\CaptainCore\Asterisk\FeatureStateRehydrate;

/** After Sync & Apply: QueueAdd dynamic agents + restore pause (AMI + captain-qpause device). */
final class QueueFeatureStateRehydrate implements FeatureStateRehydrate
{
    public function __construct(
        private readonly QueueService $queues,
    ) {
    }

    public function rehydrateIntoAsterisk(): void
    {
        $this->queues->rehydrateDynamicMembers();
    }
}
