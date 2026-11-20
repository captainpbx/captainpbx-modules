<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Extensions\Module;

/**
 * Idle CFA toggle (*72 + dest, or *72 alone to clear) and DND toggle (*78).
 * Live path: AstDB CF + Custom:captain-pres; UserEvent syncs MariaDB.
 */
final class ExtensionFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'ext.cfa_set',
                Module::ID,
                'Call forward always (toggle)',
                '*72',
                true,
                true,
                'Dial from an idle phone (your extension must show as the caller ID). *72 followed immediately by a destination, for example *721002, turns always-forward on (or changes the destination). Dial the same *72 plus that number again, or dial *72 alone, to turn it off. You hear a beep; when setting, the digits are spoken back. Does not change busy or no-answer forward. Takes effect immediately.',
                true,
            ),
            new FeatureCodeDecl(
                'ext.dnd_toggle',
                Module::ID,
                'Do not disturb (toggle)',
                '*78',
                true,
                false,
                'Dial *78 from an idle phone to toggle Do Not Disturb for your extension. First dial turns DND on (callers get busy treatment / voicemail); dial again turns it off so you ring normally. One code only — no separate on/off digits. Your BLF / presence lamp updates. Takes effect immediately.',
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        $cfFam = EndpointName::callForwardFamily();
        $pres = EndpointName::presenceDevice($slug, '${CALLERID(num)}');
        $presState = EndpointName::presenceDeviceState($slug, '${CALLERID(num)}');

        return match ($featureId) {
            'ext.cfa_set' => $this->cfaToggle($slug, $cfFam, $effectivePattern),
            'ext.dnd_toggle' => [
                'NoOp(CaptainPBX DND toggle ' . $slug . ')',
                'GotoIf($["${CALLERID(num)}" = ""]?bad)',
                'Set(CAPTAIN_PRES=${' . $presState . '})',
                'GotoIf($["${CAPTAIN_PRES}" = "INUSE"]?dndoff)',
                'Set(DEVICE_STATE(' . $pres . ')=INUSE)',
                'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: dnd_on,Exten: ${CALLERID(num)})',
                'Playback(beep)',
                'Hangup()',
                'n(dndoff),Set(DEVICE_STATE(' . $pres . ')=NOT_INUSE)',
                'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: dnd_off,Exten: ${CALLERID(num)})',
                'Playback(beep)',
                'Hangup()',
                'n(bad),Playback(ss-noservice)',
                'Hangup()',
            ],
            default => [],
        };
    }

    /** @return list<string> */
    private function cfaToggle(string $slug, string $cfFam, string $pattern): array
    {
        $offset = strlen($pattern);
        $key = $cfFam . '/' . $slug . '/${CALLERID(num)}';

        return [
            'NoOp(CaptainPBX CFA toggle ' . $slug . ')',
            'GotoIf($["${CALLERID(num)}" = ""]?bad)',
            'Set(CAPTAIN_CF_DEST=${EXTEN:' . $offset . '})',
            'GotoIf($["${CAPTAIN_CF_DEST}" = ""]?maybeoff)',
            'GotoIf($["${CAPTAIN_CF_DEST}" = "${CALLERID(num)}"]?bad)',
            'Set(CAPTAIN_CF_CUR=${DB(' . $key . ')})',
            'GotoIf($["${CAPTAIN_CF_CUR}" = "${CAPTAIN_CF_DEST}"]?clear)',
            'Set(DB(' . $key . ')=${CAPTAIN_CF_DEST})',
            'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: cfa_set,Exten: ${CALLERID(num)},Dest: ${CAPTAIN_CF_DEST})',
            'Playback(beep)',
            'SayDigits(${CAPTAIN_CF_DEST})',
            'Hangup()',
            'n(maybeoff),Set(CAPTAIN_CF_CUR=${DB(' . $key . ')})',
            'GotoIf($["${CAPTAIN_CF_CUR}" = ""]?bad)',
            'n(clear),Set(CAPTAIN_CF_OLD=${DB_DELETE(' . $key . ')})',
            'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: cfa_clear,Exten: ${CALLERID(num)})',
            'Playback(beep)',
            'Hangup()',
            'n(bad),Playback(ss-noservice)',
            'Hangup()',
        ];
    }
}
