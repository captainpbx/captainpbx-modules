<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

/**
 * Turns the text an admin typed into the lines Asterisk reads.
 *
 * Every typed line keeps its number (plus one header line), so a message from
 * Asterisk points at the line the admin sees. A section that cannot work is
 * commented out: Asterisk would otherwise ignore the rest of the file.
 */
final class CustomFileRenderer
{
    public const HEADER_LINES = 1;
    public const LEFT_OUT = ';left out: ';
    public const MAX_BYTES = 32000;
    private const HEADER = '; Own settings from Captain Forge. Change them on the Asterisk Config page.';

    /**
     * @param string $ours generated text of the same file, to know which sections exist
     */
    public function render(string $file, string $text, string $ours): RenderedFile
    {
        $rules = CustomFiles::ALL[$file] ?? throw new \InvalidArgumentException('Unknown file');
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $known = self::sections($ours);
        foreach ($rules['known'] as $name) {
            $known[$name] ??= [];
        }
        $problems = [];
        $general = [];
        $rest = [];
        // 'general', 'rest', 'out' (left out) or '' before the first section
        $target = isset($rules['only']) ? 'general' : '';
        foreach ($lines as $i => $raw) {
            $number = $i + 1;
            $line = trim($raw);
            $g = '';
            $r = '';
            $code = null;
            $name = '';
            if (strlen($raw) > 2000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $raw) === 1) {
                $code = 'bad_text';
            } elseif (str_contains($line, ';--')) {
                $code = 'block_comment';
            } elseif ($line === '' || $line[0] === ';') {
                $r = $line;
            } elseif ($line[0] === '#') {
                $code = 'directive';
                $name = strtok($line, " \t") ?: '#';
            } elseif ($line[0] === '[') {
                if (preg_match('/^\[([^\[\]]{1,190})\]\s*(?:\(([^()]*)\))?\s*(?:;.*)?$/', $line, $m) !== 1) {
                    $code = 'bad_section';
                    $target = 'out';
                } else {
                    $name = trim($m[1]);
                    $options = array_values(array_filter(array_map(trim(...), explode(',', $m[2] ?? '')), static fn (string $o): bool => $o !== ''));
                    if (isset($rules['only']) && !in_array($name, $rules['only'], true)) {
                        $code = 'only_general';
                        $target = 'out';
                    } elseif ($name === 'general' && $rules['general']) {
                        $target = 'general';
                    } else {
                        [$header, $code] = $this->header($file, $name, $options, $known, self::typeBelow($lines, $i));
                        $target = $code === null ? 'rest' : 'out';
                        $r = $header;
                    }
                }
                if ($code !== null) {
                    $r = self::LEFT_OUT . $line;
                }
            } elseif (preg_match('/^[^=]+=/', $line) !== 1) {
                $code = 'not_a_setting';
                $r = self::LEFT_OUT . $line;
            } elseif (in_array(strtolower(trim((string) strstr($line, '=', true))), $rules['elsewhere'] ?? [], true)) {
                $code = 'elsewhere';
                $name = trim((string) strstr($line, '=', true));
            } elseif ($target === '') {
                $code = 'no_section';
            } elseif ($target === 'general') {
                $g = $line;
            } elseif ($target === 'rest') {
                $r = $line;
            } else {
                $r = self::LEFT_OUT . $line;
            }
            if ($code !== null) {
                $problems[] = ['code' => $code, 'line' => $number, 'name' => mb_substr($name, 0, 190)];
                if ($r === '') {
                    $r = self::LEFT_OUT . preg_replace('/[\x00-\x1f]/', ' ', mb_substr($line, 0, 200));
                }
            }
            $general[] = $g;
            $rest[] = $r;
        }

        return new RenderedFile($this->body(self::lastWins($general)), $this->body($rest), $problems);
    }

    /**
     * @param list<string> $options
     * @param array<string, list<string>> $known section name => object types, extended with own sections
     * @return array{string, ?string}
     */
    private function header(string $file, string $name, array $options, array &$known, string $type): array
    {
        $exists = array_key_exists($name, $known);
        foreach ($options as $option) {
            if ($option === '!') {
                continue;
            }
            if ($option === '+') {
                if (!$exists) {
                    return ['', 'missing_section'];
                }
                continue;
            }
            if (str_starts_with($option, '+')) {
                if (preg_match('/^\+type=([a-z0-9_-]+)$/', $option, $m) !== 1) {
                    return ['', 'bad_section'];
                }
                if (!$exists || !in_array($m[1], $known[$name], true)) {
                    return ['', 'missing_section'];
                }
                continue;
            }
            if (!array_key_exists($option, $known)) {
                return ['', 'missing_section'];
            }
        }
        if ($exists && (CustomFiles::ALL[$file]['repeat'] ?? false) && in_array($options, [[], ['+']], true)) {
            return ['[' . $name . ']', null];
        }
        if ($options === [] && $exists) {
            if ($file !== 'pjsip') {
                return ['[' . $name . '](+)', null];
            }
            if ($type === '') {
                return ['', 'needs_type'];
            }
            if (in_array($type, $known[$name], true)) {
                return ['[' . $name . '](+type=' . $type . ')', null];
            }
        }
        if ($file === 'pjsip' && $options === [] && $type === '') {
            return ['', 'missing_section'];
        }
        $known[$name] ??= [];
        if ($type !== '') {
            $known[$name][] = $type;
        }

        return ['[' . $name . ']' . ($options === [] ? '' : '(' . implode(',', $options) . ')'), null];
    }

    /** @param list<string> $lines */
    private static function typeBelow(array $lines, int $at): string
    {
        for ($i = $at + 1, $n = count($lines); $i < $n; $i++) {
            $line = trim($lines[$i]);
            if ($line !== '' && $line[0] === '[') {
                break;
            }
            if (preg_match('/^type\s*=>?\s*([a-z0-9_-]+)/i', $line, $m) === 1) {
                return strtolower($m[1]);
            }
        }

        return '';
    }

    /** @return array<string, list<string>> */
    public static function sections(string $text): array
    {
        $out = [];
        $current = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^\[([^\[\]]+)\]/', $line, $m) === 1) {
                $current = trim($m[1]);
                $out[$current] ??= [];
            } elseif ($current !== null && preg_match('/^type\s*=>?\s*([a-z0-9_-]+)/i', $line, $m) === 1) {
                $out[$current][] = strtolower($m[1]);
            }
        }

        return $out;
    }

    /**
     * Asterisk keeps the first value in these files, people expect the last one they typed.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function lastWins(array $lines): array
    {
        $seen = [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $key = strtolower(trim((string) strstr($lines[$i], '=', true)));
            if ($key === '' || preg_match('/_(deny|permit|acl|blacklist)$/', $key) === 1) {
                continue;
            }
            if (isset($seen[$key])) {
                $lines[$i] = '';
            }
            $seen[$key] = true;
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private function body(array $lines): string
    {
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return self::HEADER . "\n" . ($lines === [] ? '' : implode("\n", $lines) . "\n");
    }
}
