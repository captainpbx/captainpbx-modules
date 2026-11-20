<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Jobs;

use CaptainPbx\Modules\CaptainShield\Service\CaptainShieldHealthAlert;
use CaptainPbx\Modules\CaptainShield\Service\CaptainShieldIntrusionBan;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class IdsPollJobHandler implements JobHandler
{
    public function __construct(
        private readonly CaptainShieldIntrusionBan $ids,
        private readonly CaptainShieldHealthAlert $healthAlert,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainshield-ids-poll';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        try {
            $this->healthAlert->sync();
        } catch (\Throwable) {
        }
        $result = $this->ids->pollHostDetectors();

        return sprintf(
            'polled=%s failures=%d banned=%d (%s)',
            $result['polled'] ? 'yes' : 'no',
            $result['failures'],
            $result['banned'],
            $result['message'],
        );
    }
}
