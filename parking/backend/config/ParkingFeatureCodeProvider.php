<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Parking\Module;
use CaptainPbx\Modules\Parking\Service\ParkingService;

/** Idle *70 → default parking lot. Body only - Core owns [tenant-*-features]. */
final class ParkingFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly ParkingService $parking,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'parking.default_lot',
                Module::ID,
                'Default parking lot',
                '*70',
                true,
                false,
                'Dial *70 from an idle phone to park yourself into the tenant default parking lot (same as dialing that lot’s extension). Asterisk announces the parking slot number so someone else can pick the call up by dialing that slot. Use this when you want to park without remembering the lot extension. There is no separate “park while on a call” star code — to park a live call, transfer the other party to a parking lot or slot, or use Park in the portal.',
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        if ($featureId !== 'parking.default_lot') {
            return [];
        }
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        // Feature codes can compile before the parking dialplan seeds the Default lot, so seed
        // it here too; otherwise *70 says "no default lot" until the next Apply.
        try {
            $this->parking->ensureDefault($context);
        } catch (ValidationException) {
            // Lot 70 / 71 already used - admin must add a lot.
        }
        $lotExt = null;
        foreach ($this->factory->tenant('parking_lots', $context)->filter([['is_default', '=', 1], ['enabled', '=', 1]]) as $row) {
            $lotExt = (string) $row['lot_extension'];
            break;
        }
        if ($lotExt === null || !preg_match('/^[0-9]{2,8}$/', $lotExt)) {
            return [
                'NoOp(CaptainPBX no default parking lot)',
                'Playback(ss-noservice)',
                'Hangup()',
            ];
        }

        return [
            'NoOp(CaptainPBX default park ' . $slug . ')',
            'Goto(' . EndpointName::parking($slug) . ',' . $lotExt . ',1)',
        ];
    }
}
