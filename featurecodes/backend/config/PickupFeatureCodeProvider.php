<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\FeatureCodes\Module;

/** Idle *8 group pickup, ** plus extension directed pickup and the *43 echo test. Same codes for desk SIP and portal. */
final class PickupFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'call.group_pickup',
                Module::ID,
                'Call pickup',
                '*8',
                true,
                false,
                'Dial *8 from an idle phone to answer a call that is ringing on another phone in your pickup group. Your extension and the ringing extension must share a pickup group (configured on the extension). If nothing eligible is ringing, the attempt fails. Use directed pickup (** plus extension) when you need a specific ringing phone outside the group rules.',
            ),
            new FeatureCodeDecl(
                'call.directed_pickup',
                Module::ID,
                'Directed pickup',
                '**',
                true,
                true,
                'Dial from an idle phone: ** followed immediately by the ringing extension, for example **1002. Answers that specific ringing call even when you are not in the same pickup group. Digits after ** are the extension only. If that extension is not ringing, pickup fails. Group pickup (*8) answers any eligible ringing call in your group without naming an extension.',
            ),
            new FeatureCodeDecl(
                'call.echo_test',
                Module::ID,
                'Echo test',
                '*43',
                true,
                false,
                'Dial *43 from any phone to check its sound. A short message plays, then you hear your own voice back. Press any key to skip the message and # to finish. The test ends by itself after 90 seconds. Hearing the message means sound reaches the phone; hearing yourself means sound also reaches the phone system. Test audio in the browser phone uses this code, so it stops working there when the code is turned off.',
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        if ($featureId === 'call.group_pickup') {
            return [
                'NoOp(CaptainPBX group pickup ' . $slug . ')',
                'Pickup()',
                'Hangup()',
            ];
        }
        if ($featureId === 'call.echo_test') {
            return [
                'NoOp(CaptainPBX echo test ' . $slug . ')',
                'Answer()',
                'Set(TIMEOUT(absolute)=90)',
                // Read plays the message and lets any key skip it.
                'Read(CAPTAIN_ECHO_SKIP,demo-echotest,1,,1,1)',
                'Playback(beep)',
                'Echo()',
                'Playback(demo-echodone)',
                'Hangup()',
            ];
        }
        if ($featureId === 'call.directed_pickup') {
            $offset = strlen($effectivePattern);

            return [
                'NoOp(CaptainPBX directed pickup ' . $slug . ')',
                'Pickup(${EXTEN:' . $offset . '}@PICKUPMARK)',
                'Pickup(${EXTEN:' . $offset . '}@' . EndpointName::extensions($slug) . ')',
                'Hangup()',
            ];
        }

        return [];
    }
}
