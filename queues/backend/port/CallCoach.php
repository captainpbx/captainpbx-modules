<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Port;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/**
 * Supervisor listen / whisper / barge. Implemented with AMI Originate + ChanSpy.
 * Command Center calls this port - modules never shell_exec or edit Asterisk.
 */
interface CallCoach
{
    /**
     * Ring the supervisor's phone, then ChanSpy the agent's active PJSIP endpoint.
     *
     * @return array{ok: bool, mode: string, message?: string}
     */
    public function start(
        TenantContext $context,
        string $mode,
        string $supervisorExtensionId,
        string $agentExtensionId,
        ?string $queueId = null,
    ): array;
}
