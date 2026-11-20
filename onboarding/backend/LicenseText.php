<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Onboarding;

/**
 * Terms shown in the first setup step: NOTICE (AGPL plus the section 7 terms),
 * the telecommunications disclaimer, and the full license text.
 *
 * Bump VERSION whenever any of those files change in a way administrators must
 * accept again. Appliances that accepted an older version are sent back to the
 * license step on their next sign-in.
 */
final class LicenseText
{
    public const VERSION = '5';

    public const SPDX = 'AGPL-3.0-or-later';

    /** Shown first, in this order. LICENSE is long, so it goes last. */
    private const FILES = ['NOTICE', 'DISCLAIMER.md', 'LICENSE'];

    /**
     * Directories that may hold the legal files, most specific first.
     *
     * @return list<string>
     */
    public static function candidateRoots(): array
    {
        $roots = [];
        $core = getenv('CAPTAINCORE_ROOT') ?: ($_ENV['CAPTAINCORE_ROOT'] ?? '');
        if (is_string($core) && $core !== '') {
            $roots[] = rtrim($core, '/');
        }
        $roots[] = dirname(__DIR__, 3) . '/captaincore';
        $roots[] = dirname(__DIR__, 2);

        return $roots;
    }

    public static function load(): string
    {
        foreach (self::candidateRoots() as $root) {
            $parts = [];
            foreach (self::FILES as $name) {
                $path = $root . '/' . $name;
                if (!is_readable($path)) {
                    continue 2;
                }
                $text = file_get_contents($path);
                if (!is_string($text) || trim($text) === '') {
                    continue 2;
                }
                $parts[] = trim($text);
            }

            return implode("\n\n\n", $parts) . "\n";
        }

        return self::bundled();
    }

    /**
     * Used only when the legal files are missing from the install.
     */
    public static function bundled(): string
    {
        return <<<'TXT'
CaptainPBX
Copyright (C) 2026 CaptainPBX and contributors
https://www.captainpbx.com

CaptainPBX is free software under the GNU Affero General Public License,
version 3 or (at your option) any later version, with additional terms
under section 7 of that license. The full license is at
https://www.gnu.org/licenses/agpl-3.0.txt and the additional terms are in
the NOTICE file at https://github.com/captainpbx/captaincore.

In short, the additional terms require you to:
- keep the "Powered by CaptainPBX" attribution, the source code link and
  the license link in every user interface;
- not present a modified version as CaptainPBX or an official release;
- not use the CaptainPBX names or logos except as the trademark policy
  allows (TRADEMARKS.md).

THERE IS NO WARRANTY FOR THE PROGRAM, TO THE EXTENT PERMITTED BY
APPLICABLE LAW. THE PROGRAM IS PROVIDED "AS IS".

Telecommunications disclaimer (DISCLAIMER.md):
CaptainPBX is not a certified emergency calling service; outages and
misconfiguration can stop emergency calls. You, the operator, are solely
responsible for securing the system, toll fraud and carrier charges,
recording and transcription consent, consent for automated reminder
calls, keeping other ways to raise an alarm when using emergency
codes, data protection, and lawful use of all calls and
messages. The authors, copyright holders and contributors
are not liable for any of these.
TXT;
    }
}
