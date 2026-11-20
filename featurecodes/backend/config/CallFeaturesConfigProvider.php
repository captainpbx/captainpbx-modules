<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;

/**
 * Appliance-wide in-call DTMF map (features.conf overlay). Never writes /etc/asterisk.
 */
final class CallFeaturesConfigProvider implements ConfigProvider
{
    public function fragments(): array
    {
        $body = "; CaptainPBX generated in-call features — do not edit\n\n";
        $body .= "[general]\n";
        $body .= "pickupexten = *8\n";
        // Wait for the second digit of *2 instead of treating * as hangup.
        $body .= "featuredigittimeout = 1500\n";
        $body .= "transferdigittimeout = 3\n";
        $body .= "atxfernoanswertimeout = 15\n";
        $body .= "atxferloopdelay = 2\n";
        // Hang-up during DTMF attended transfer completes it (desk SIP and portal).
        $body .= "atxferdropcall = no\n";
        $body .= "atxfercallbackretries = 2\n";
        $body .= "atxferabort = *0\n";
        $body .= "atxfercomplete = *4\n";
        $body .= "atxferthreeway = *5\n";
        $body .= "xfersound = beep\n";
        $body .= "xferfailsound = beeperr\n\n";
        $body .= "[featuremap]\n";
        $body .= "atxfer => *2\n";
        $body .= "blindxfer => ##\n";
        $body .= "automixmon => *1\n";
        // Builtin default is "*" which completes before *2. Keep hangup off "*".
        $body .= "disconnect => *9\n\n";
        $body .= "[applicationmap]\n";
        $body .= "pauserec => *3,self/callee,MixMonitorMute,read\n";

        return [new ConfigFragment('features_captain.conf', $body, 'featurecodes')];
    }
}
