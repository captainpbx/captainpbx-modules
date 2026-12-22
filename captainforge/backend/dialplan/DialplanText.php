<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Dialplan;

/** Reads a piece of dialplan and finds what Asterisk would only notice during a call. */
final class DialplanText
{
    /** Names of contexts we make ourselves. */
    private const OURS = '/^(?:tenant|cc|cx|captain|default$|general$|globals$|parkedcalls)(?:-|$)/i';

    /** @return list<string> context names in the order of the text; the first one is where the step starts */
    public static function contexts(string $text): array
    {
        preg_match_all('/^[ \t]*\[([^\]\n]+)\]/m', $text, $m);

        return array_values(array_unique(array_map(trim(...), $m[1])));
    }

    /**
     * @param array<string, true> $taken context names in use elsewhere
     * @param list<string> $applications what this Asterisk knows; empty when it is not known yet
     * @return array{problems: list<array{code: string, line: int, name: string, text: string}>, warnings: list<array{code: string, line: int, name: string, text: string}>}
     */
    public static function check(string $text, array $taken, array $applications = []): array
    {
        $problems = [];
        $bad = static function (string $code, int $line, string $name = '') use (&$problems): void {
            $problems[] = ['code' => $code, 'line' => $line, 'name' => $name, 'text' => ''];
        };
        $known = array_fill_keys(array_map(strtolower(...), $applications), true);
        $context = null;
        $extension = false;
        $starts = [];
        $returns = [];
        foreach (explode("\n", $text) as $i => $raw) {
            $no = $i + 1;
            if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $raw) === 1 || strlen($raw) > 1000) {
                $bad('bad_text', $no);
                continue;
            }
            if (str_starts_with(ltrim($raw), ';--')) {
                $bad('block_comment', $no);
                continue;
            }
            $line = trim((string) preg_replace('/(?<!\\\\);.*$/', '', $raw));
            if ($line === '') {
                continue;
            }
            if ($line[0] === '#') {
                $bad('directive', $no, (string) strtok($line, " \t"));
                continue;
            }
            if ($line[0] === '[') {
                $extension = false;
                if (preg_match('/^\[([A-Za-z][A-Za-z0-9_-]{0,59})\]$/', $line, $m) !== 1) {
                    $bad('bad_context', $no);
                    $context = '';
                    continue;
                }
                $context = $m[1];
                if (preg_match(self::OURS, $context) === 1 || isset($taken[strtolower($context)])) {
                    $bad('context_taken', $no, $context);
                } elseif (isset($starts[$context])) {
                    $bad('context_twice', $no, $context);
                }
                $starts[$context] ??= [];
                continue;
            }
            if ($context === null) {
                $bad('no_context', $no);
                continue;
            }
            if (preg_match('/^include\s*=>?\s*\S+$/i', $line) === 1) {
                continue;
            }
            if (preg_match('/^same\s*=>?\s*([^,]+),(.+)$/i', $line, $m) === 1) {
                if (!$extension) {
                    $bad('no_exten', $no);
                    continue;
                }
                $step = $m[2];
            } elseif (preg_match('/^exten\s*=>?\s*([^,]+),([^,]+),(.+)$/i', $line, $m) === 1) {
                $extension = true;
                $starts[$context][trim($m[1])] = true;
                $step = $m[3];
            } else {
                $bad('not_dialplan', $no);
                continue;
            }
            $step = trim($step);
            if (substr_count($step, '{') !== substr_count($step, '}') || (str_contains($step, '(') && !str_ends_with($step, ')'))) {
                $bad('brackets', $no);
                continue;
            }
            $applicationNames = [trim((string) strtok($step, '('))];
            if (preg_match('/^(?:ExecIf|TryExec|Exec)\s*\(/i', $step) === 1) {
                // The programs inside: ExecIf(condition?App(…):Other(…)) and TryExec(App(…)).
                preg_match_all('/(?:\?|\):|^(?:Try)?Exec\()\s*([A-Za-z][A-Za-z0-9_]*)\s*\(/i', $step, $inner);
                $applicationNames = [...$applicationNames, ...$inner[1]];
            }
            foreach ($applicationNames as $name) {
                if ($known !== [] && !isset($known[strtolower($name)])) {
                    $bad('unknown_app', $no, $name);
                }
                if (strcasecmp($name, 'Return') === 0) {
                    $returns[$context] = true;
                }
            }
        }
        $first = self::contexts($text)[0] ?? null;
        $warnings = [];
        if ($problems === []) {
            if ($first === null) {
                $bad('no_context', 1);
            } elseif (!isset($starts[$first]['s'])) {
                $bad('no_start', 0, $first);
            } elseif (!isset($returns[$first])) {
                $warnings[] = ['code' => 'no_return', 'line' => 0, 'name' => $first, 'text' => ''];
            }
        }

        return ['problems' => $problems, 'warnings' => $warnings];
    }
}
