<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class TeamsMapper
{
    /** @var list<string> */
    private const SEEDED = ['sales', 'support'];

    /** @var list<string> */
    private const EVERYONE = ['all users'];

    /**
     * @param list<array<string, mixed>> $groups
     * @param array<string, array<string, mixed>> $settingsByGroup
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $groups, array $settingsByGroup = []): array
    {
        $out = [];
        $seen = [];
        foreach ($groups as $group) {
            $name = trim((string) ($group['groupname'] ?? $group['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $id = (string) ($group['id'] ?? $name);
            $key = mb_strtolower($name);
            $status = 'new';
            $issues = [];
            if (in_array($key, self::EVERYONE, true)) {
                // The old system's built-in group holds every user. As a team it would only repeat the whole
                // organization, so it is left out (status skip; it cannot be brought back from the review).
                $status = 'skip';
                $issues[] = ['severity' => 'info', 'code' => 'builtin_group'];
            }
            if (isset($seen[$key])) {
                $issues[] = [
                    'severity' => 'warning',
                    'code' => 'duplicate_team_name',
                    'suggestion' => ['merge_into' => $seen[$key]],
                ];
            }
            $seen[$key] = $name;
            if (in_array($key, self::SEEDED, true) && $status === 'new') {
                $issues[] = [
                    'severity' => 'info',
                    'code' => 'seeded_team_match',
                    'suggestion' => ['merge_into' => $name, 'default' => 'merge'],
                ];
            }
            $out[] = [
                'kind' => 'team',
                'natural_key' => 'name:' . $key,
                'payload' => [
                    'name' => $name,
                    'description' => '',
                    'source_id' => $id,
                ],
                'status' => $status,
                'issues' => $issues,
            ];
        }

        return $out;
    }
}
