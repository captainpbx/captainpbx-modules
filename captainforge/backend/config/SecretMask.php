<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

/** Hides passwords and voicemail PINs before config text is shown. */
final class SecretMask
{
    public static function text(string $file, string $text): string
    {
        $text = (string) preg_replace('/^(\s*[^;\n=]*(?:pass|secret|token|cred|md5)[^\n=]*=>?[ \t]*)(?!yes|no\b)\S[^\n]*$/im', '$1••••••', $text);
        if ($file === 'voicemail') {
            $text = (string) preg_replace('/^(\s*[0-9*#]+\s*=>\s*)[^,\n]*/m', '$1••••••', $text);
        }

        return $text;
    }
}
