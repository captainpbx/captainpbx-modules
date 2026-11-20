<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\Queues\Port\CallCoach;

final class NullCallCoach implements CallCoach
{
    public function start(
        TenantContext $context,
        string $mode,
        string $supervisorExtensionId,
        string $agentExtensionId,
        ?string $queueId = null,
    ): array {
        return ['ok' => false, 'mode' => CoachMode::normalize($mode), 'message' => 'unavailable'];
    }
}
