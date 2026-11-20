<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\FeatureCodes\Module;

/** Idle *8 group pickup and ** plus extension directed pickup. Same codes for desk SIP and portal. */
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
