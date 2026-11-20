<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Queues\Module;

/**
 * Idle queue agent toggles: login/logout (*45) and pause/ready (*47).
 *
 * Dial *45 (or *47) for every queue you belong to, or *45 + queue number
 * (for example *45600) for one queue. *450 still means every queue.
 *
 * Prompt uses Asterisk English sounds based on Custom device state before the
 * async toggle runs: agent-loginok / agent-loggedoff, activated / de-activated.
 */
final class QueueFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'queue.login',
                Module::ID,
                'Queue agent login (toggle)',
                '*45',
                true,
                true,
                'Dial from an idle phone. *45 (or *450) logs you in to every queue you are assigned to as a login agent; dial it again to log out. *45 followed by the queue number (for example *45600) toggles that queue only. Permanent agents stay in the queue. You hear login or logout confirmation.',
                true,
            ),
            new FeatureCodeDecl(
                'queue.pause',
                Module::ID,
                'Queue agent pause (toggle)',
                '*47',
                true,
                true,
                'Dial from an idle phone. *47 (or *470) pauses you in every queue you belong to (reason Break); dial it again to become ready. *47 followed by the queue number (for example *47600) toggles that queue only. You hear a pause or ready confirmation.',
                true,
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        $code = match ($featureId) {
            'queue.login' => 'queue_login',
            'queue.pause' => 'queue_pause',
            default => '',
        };
        if ($code === '') {
            return [];
        }
        $offset = strlen($effectivePattern);
        $loginDev = EndpointName::queueLoginDeviceState($slug, '${CALLERID(num)}');
        $pauseDev = EndpointName::queuePauseDeviceState($slug, '${CALLERID(num)}');

        if ($code === 'queue_login') {
            return [
                'NoOp(CaptainPBX ' . $code . ' ' . $slug . ')',
                'GotoIf($["${CALLERID(num)}" = ""]?bad)',
                'Set(CAPTAIN_QDEST=${EXTEN:' . $offset . '})',
                'Set(CAPTAIN_QDEST=${IF($["${CAPTAIN_QDEST}" = ""]?0:${CAPTAIN_QDEST})})',
                'Set(CAPTAIN_QLOGIN=${' . $loginDev . '})',
                'GotoIf($["${CAPTAIN_QLOGIN}" = "INUSE"]?logging_out:logging_in)',
                'n(logging_in),UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: ' . $code . ',Exten: ${CALLERID(num)},Dest: ${CAPTAIN_QDEST})',
                'Playback(agent-loginok)',
                'Hangup()',
                'n(logging_out),UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: ' . $code . ',Exten: ${CALLERID(num)},Dest: ${CAPTAIN_QDEST})',
                'Playback(agent-loggedoff)',
                'Hangup()',
                'n(bad),Playback(ss-noservice)',
                'Hangup()',
            ];
        }

        return [
            'NoOp(CaptainPBX ' . $code . ' ' . $slug . ')',
            'GotoIf($["${CALLERID(num)}" = ""]?bad)',
            'Set(CAPTAIN_QDEST=${EXTEN:' . $offset . '})',
            'Set(CAPTAIN_QDEST=${IF($["${CAPTAIN_QDEST}" = ""]?0:${CAPTAIN_QDEST})})',
            'Set(CAPTAIN_QPAUSE=${' . $pauseDev . '})',
            'GotoIf($["${CAPTAIN_QPAUSE}" = "INUSE"]?going_ready:going_pause)',
            'n(going_pause),UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: ' . $code . ',Exten: ${CALLERID(num)},Dest: ${CAPTAIN_QDEST})',
            'Playback(de-activated)',
            'Hangup()',
            'n(going_ready),UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: ' . $code . ',Exten: ${CALLERID(num)},Dest: ${CAPTAIN_QDEST})',
            'Playback(activated)',
            'Hangup()',
            'n(bad),Playback(ss-noservice)',
            'Hangup()',
        ];
    }
}
