<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\CallStep;

/**
 * Sends a call on by the answer of a script or dialplan step. A rule is the match key of a line:
 * is:vip, sw:90 (starts with) or bt:1:99 (between). "else" and "failed" are always there.
 */
final class StepRouting
{
    public const RULE = '/^(?:(is|sw):([A-Za-z0-9_-]{1,24})|(bt):(-?\d{1,12}):(-?\d{1,12}))$/';
    private const RESULT = '${' . CallStep::RESULT . '}';

    public static function isRule(string $key): bool
    {
        return preg_match(self::RULE, $key) === 1;
    }

    /**
     * The rules in the order they are checked.
     *
     * @param array<string, mixed> $config
     * @param list<array<string, mixed>> $edges lines that leave the step
     * @return list<string>
     */
    public static function rules(array $config, array $edges): array
    {
        $order = is_array($config['rules'] ?? null) ? array_filter($config['rules'], is_string(...)) : [];
        $keys = array_map(static fn (array $e): string => (string) ($e['match_key'] ?? ''), $edges);

        $rules = array_values(array_filter(array_unique([...$order, ...$keys]), self::isRule(...)));
        usort($rules, static fn (string $a, string $b): int => self::rank($a) <=> self::rank($b));

        return $rules;
    }

    /** The closest rule comes first: a word, then the longest start, then the smallest range. @return array{int, int} */
    private static function rank(string $rule): array
    {
        preg_match(self::RULE, $rule, $m);

        return match (true) {
            ($m[3] ?? '') === 'bt' => [2, abs((int) $m[5] - (int) $m[4])],
            $m[1] === 'sw' => [1, -strlen($m[2])],
            default => [0, 0],
        };
    }

    /**
     * @param list<string> $rules
     * @param array<string, string> $targets match key => where to go; only connected ones
     */
    public static function dialplan(array $rules, array $targets, bool $dialNumber, string $slug): string
    {
        $else = $targets['else'] ?? '';
        $go = static fn (string $condition, string $to): string => ' same => n,GotoIf($[' . $condition . ']?' . $to . ")\n";
        $body = $go('"${' . CallStep::STATE . '}" != "ok"', ($targets['failed'] ?? $else) ?: 'nowhere');
        // Letters in any size are the same answer. x keeps 007 and 7 apart.
        $body .= ' same => n,Set(CAPTAIN_STEP_WORD=x${TOLOWER(' . self::RESULT . ")})\n";
        $body .= ' same => n,Set(CAPTAIN_STEP_NUMBER=${IF($[${REGEX("^-?[0-9]+([.][0-9]+)?$" ' . self::RESULT . ')}]?' . self::RESULT . ":)})\n";
        foreach ($rules as $rule) {
            if (!isset($targets[$rule]) || preg_match(self::RULE, $rule, $m) !== 1) {
                continue; // Not connected: such calls take "anything else".
            }
            if (($m[3] ?? '') === 'bt') {
                $low = min((int) $m[4], (int) $m[5]);
                $high = max((int) $m[4], (int) $m[5]);
                $body .= $go('"${CAPTAIN_STEP_NUMBER}" != "" & 0${CAPTAIN_STEP_NUMBER} >= ' . $low . ' & 0${CAPTAIN_STEP_NUMBER} <= ' . $high, $targets[$rule]);
                continue;
            }
            $word = strtolower($m[2]);
            $part = $m[1] === 'sw' ? '${CAPTAIN_STEP_WORD:0:' . (strlen($word) + 1) . '}' : '${CAPTAIN_STEP_WORD}';
            $body .= $go('"' . $part . '" = "x' . $word . '"', $targets[$rule]);
        }
        if ($dialNumber) {
            // Only numbers of this organization. These contexts hold them one by one, without patterns.
            foreach ([EndpointName::extensions($slug), EndpointName::ringgroups($slug), EndpointName::queues($slug)] as $context) {
                $body .= $go('"${CAPTAIN_STEP_NUMBER}" != "" & ${DIALPLAN_EXISTS(' . $context . ',' . self::RESULT . ',1)}', $context . ',' . self::RESULT . ',1');
            }
        }

        return $body . ($else === '' ? '' : " same => n,Goto({$else})\n") . " same => n(nowhere),Hangup()\n";
    }
}
