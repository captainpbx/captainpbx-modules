<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Config;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Voicemail\Module;
use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;

/** Check-voicemail feature code (*97 default). Body only - Core owns [tenant-*-features]. */
final class VoicemailFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly VoicemailStorage $storage,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'voicemail.check',
                Module::ID,
                'Check voicemail',
                '*97',
                true,
                false,
                'Dial *97 from an idle phone to open your own mailbox (matched from your caller ID / extension). Enter your PIN, then use the mailbox menu to listen to messages or record unavailable, busy, name, and temporary greetings. While a temporary greeting is recorded, callers hear it instead of busy or unavailable. The portal voicemail page is a separate path for the signed-in user.',
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        if ($featureId !== 'voicemail.check') {
            return [];
        }
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        $vmCtx = $this->storage->asteriskContext($slug);

        return [
            'NoOp(CaptainPBX check voicemail ' . $slug . ')',
            'VoiceMailMain(${CALLERID(num)}@' . $vmCtx . ')',
            'Hangup()',
        ];
    }
}
