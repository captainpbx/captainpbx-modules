<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Config;

use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Telephony\VoicemailDialHints;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Per-number VoiceMail exit contexts (feature codes live in Core FeatureCodesDialplanProvider). */
final class VoicemailDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly VoicemailDialHints $hints,
        private readonly TenantLookup $tenants,
        private readonly VoicemailStorage $storage,
    ) {
    }

    public function fragments(): array
    {
        $enabled = [];
        foreach ($this->hints->enabledMailboxes() as $box) {
            $enabled[$box['tenant_slug']][$box['number']] = true;
        }
        $fragments = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $slug = (string) $tenant['slug'];
            $vmCtx = $this->storage->asteriskContext($slug);
            $vmExit = 'tenant-' . $slug . '-vm';
            $out = '[' . $vmExit . "]\n";
            $nums = array_keys($enabled[$slug] ?? []);
            if ($nums === []) {
                $out .= "; no voicemail boxes\n";
            } else {
                foreach ($nums as $num) {
                    $num = (string) $num;
                    $out .= 'exten => ' . $num . ',1,NoOp(CaptainPBX VM ' . $num . ")\n";
                    $out .= ' same => n,' . CallStepUserEvent::app('voicemail', $slug, '', $num) . "\n";
                    $out .= " same => n,Progress()\n";
                    $out .= " same => n,Answer()\n";
                    $out .= ' same => n,GotoIf($["${VM_DIALSTATUS}" = "BUSY"]?busy)' . "\n";
                    $out .= ' same => n,GotoIf($["${VM_DIALSTATUS}" = "CONGESTION"]?busy)' . "\n";
                    $out .= ' same => n,GotoIf($["${VM_DIALSTATUS}" = "DONTCALL"]?busy)' . "\n";
                    $out .= ' same => n,GotoIf($["${VM_DIALSTATUS}" = "CHANUNAVAIL"]?unavail)' . "\n";
                    $out .= ' same => n,VoiceMail(' . $num . '@' . $vmCtx . ",u)\n";
                    $out .= ' same => n,GotoIf($["${VMSTATUS}" != "FAILED"]?vmdone)' . "\n";
                    $out .= $this->compileUnavailFallback($num);
                    $out .= " same => n,Hangup()\n";
                    $out .= ' same => n(busy),VoiceMail(' . $num . '@' . $vmCtx . ",b)\n";
                    $out .= ' same => n,GotoIf($["${VMSTATUS}" != "FAILED"]?vmdone)' . "\n";
                    $out .= " same => n,Busy(8)\n";
                    $out .= " same => n,Hangup()\n";
                    $out .= ' same => n(unavail),VoiceMail(' . $num . '@' . $vmCtx . ",u)\n";
                    $out .= ' same => n,GotoIf($["${VMSTATUS}" != "FAILED"]?vmdone)' . "\n";
                    $out .= $this->compileUnavailFallback($num);
                    $out .= " same => n(vmdone),Hangup()\n";
                }
            }
            $fragments[] = new DialplanFragment('tenant-' . $slug . '-vm', $out, 'voicemail');
        }

        return $fragments;
    }

    private function compileUnavailFallback(string $num): string
    {
        return " same => n,Playback(vm-theperson)\n"
            . ' same => n,SayDigits(' . $num . ")\n"
            . " same => n,Playback(vm-isunavail)\n";
    }
}
