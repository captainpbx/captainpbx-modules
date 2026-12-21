<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

/**
 * Asterisk files a platform admin may add settings to, and how Asterisk reads each one.
 *
 * general: Asterisk keeps the first value it reads in [general], so own lines go in front of ours.
 * repeat:  a section may simply be written twice and the later one wins. In these files (+) would
 *          put own lines before ours, where they lose.
 * known:   sections every appliance has in the stock file, next to the ones Sync & Apply writes.
 * elsewhere: settings that have a page of their own, because the firewall must follow them.
 */
final class CustomFiles
{
    public const ALL = [
        'pjsip' => ['general' => false, 'known' => []],
        'rtp' => ['general' => true, 'known' => ['general'], 'only' => ['general'], 'elsewhere' => ['rtpstart', 'rtpend']],
        'queues' => ['general' => true, 'known' => ['general']],
        'voicemail' => ['general' => true, 'known' => ['general']],
        'musiconhold' => ['general' => false, 'known' => ['general', 'default']],
        'features' => ['general' => false, 'repeat' => true, 'known' => ['general', 'featuremap']],
        'confbridge' => ['general' => false, 'known' => []],
        'res_parking' => ['general' => false, 'repeat' => true, 'known' => ['general', 'default']],
        'logger' => ['general' => false, 'known' => ['logfiles']],
        'udptl' => ['general' => false, 'repeat' => true, 'known' => ['general']],
        'indications' => ['general' => true, 'known' => ['general']],
        'acl' => ['general' => false, 'known' => []],
    ];

    public static function has(string $file): bool
    {
        return isset(self::ALL[$file]);
    }

    /** Generated fragments that end up in this file. */
    public static function belongs(string $file, string $fragment): bool
    {
        return preg_match('/^' . preg_quote($file, '/') . '(_[a-z]+)?_captain\.conf$/', $fragment) === 1;
    }
}
