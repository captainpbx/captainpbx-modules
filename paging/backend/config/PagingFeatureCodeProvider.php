<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Paging\Module;

/** Idle *80 + extension → intercom. Prefix pattern compiled as _*80. */
final class PagingFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'paging.intercom',
                Module::ID,
                'Intercom',
                '*80',
                true,
                true,
                'Dial from an idle phone: *80 followed immediately by the target extension, for example *801002. Opens an intercom / auto-answer page to that extension (hands-free announce) instead of a normal ringing call. The INVITE includes Alert-Info, Call-Info answer-after=0, and Answer-Mode Auto; the target phone must still allow intercom or auto-answer in its own settings. Digits after *80 are the extension only — no pause between code and number.',
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        if ($featureId !== 'paging.intercom') {
            return [];
        }
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';

        return [
            'NoOp(CaptainPBX intercom ' . $slug . ')',
            'Goto(' . EndpointName::page($slug) . ',${EXTEN},1)',
        ];
    }
}
