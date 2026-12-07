<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

final class AnswerGreetingMatcher
{
    public const MAX_DURATION_MS = 15000;

    /**
     * First matching enabled rule per desk per kind. Rules must already be in sort_order.
     *
     * @param list<array{
     *     enabled: bool,
     *     on_outside: bool,
     *     on_internal: bool,
     *     audience: string,
     *     team_ids: list<string>,
     *     path: ?string,
     *     pause_ms: int
     * }> $rules
     * @param array<string, list<string>> $numbersByTeam
     * @param list<string> $allNumbers
     * @return array<string, array{out: string, in: string, pause_out: int, pause_in: int}>
     */
    public static function deskMaps(array $rules, array $numbersByTeam, array $allNumbers): array
    {
        $maps = [];
        foreach ($rules as $rule) {
            if (empty($rule['enabled']) || ($rule['path'] ?? null) === null || (string) $rule['path'] === '') {
                continue;
            }
            $desks = self::audienceNumbers($rule, $numbersByTeam, $allNumbers);
            $path = (string) $rule['path'];
            $pause = max(0, min(3000, (int) ($rule['pause_ms'] ?? 500)));
            foreach ($desks as $number) {
                if (!isset($maps[$number])) {
                    $maps[$number] = ['out' => '', 'in' => '', 'pause_out' => 0, 'pause_in' => 0];
                }
                if (!empty($rule['on_outside']) && $maps[$number]['out'] === '') {
                    $maps[$number]['out'] = $path;
                    $maps[$number]['pause_out'] = $pause;
                }
                if (!empty($rule['on_internal']) && $maps[$number]['in'] === '') {
                    $maps[$number]['in'] = $path;
                    $maps[$number]['pause_in'] = $pause;
                }
            }
        }
        foreach ($maps as $number => $row) {
            if ($row['out'] === '' && $row['in'] === '') {
                unset($maps[$number]);
            }
        }

        return $maps;
    }

    /**
     * @param array{audience: string, team_ids: list<string>} $rule
     * @param array<string, list<string>> $numbersByTeam
     * @param list<string> $allNumbers
     * @return list<string>
     */
    private static function audienceNumbers(array $rule, array $numbersByTeam, array $allNumbers): array
    {
        if (($rule['audience'] ?? 'all') !== 'teams') {
            return $allNumbers;
        }
        $byTeam = [];
        foreach ($numbersByTeam as $teamId => $nums) {
            $key = strtoupper((string) $teamId);
            foreach ($nums as $number) {
                $byTeam[$key][] = (string) $number;
            }
        }
        $out = [];
        foreach ($rule['team_ids'] ?? [] as $teamId) {
            foreach ($byTeam[strtoupper((string) $teamId)] ?? [] as $number) {
                $out[$number] = true;
            }
        }

        return array_keys($out);
    }

    public static function pauseSeconds(int $ms): string
    {
        $ms = max(0, min(3000, $ms));
        if ($ms === 0) {
            return '0';
        }

        return rtrim(rtrim(sprintf('%.3f', $ms / 1000), '0'), '.');
    }
}
