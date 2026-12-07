<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class TeamsMapper
{
    /** @var list<string> */
    private const SKIP_NAMES = [
        'all users',
        'ucp',
        'admin',
        'administrator',
        'fax',
    ];

    /** @var list<string> */
    private const SEEDED = ['sales', 'support'];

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
            $settings = $settingsByGroup[$id] ?? [];
            $admin = $this->isPermissionGroup($key, $settings);
            $builtin = $this->isBuiltin($key);
            $status = ($admin || $builtin) ? 'skip' : 'new';
            $issues = [];
            if ($builtin) {
                $issues[] = ['severity' => 'info', 'code' => 'builtin_group'];
            } elseif ($admin) {
                $issues[] = ['severity' => 'info', 'code' => 'access_group_not_team'];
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
                    'description' => trim((string) ($group['description'] ?? '')),
                    'source_id' => $id,
                ],
                'status' => $status,
                'issues' => $issues,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function isPermissionGroup(string $name, array $settings): bool
    {
        foreach (['pbx_admin', 'pbx_login'] as $flag) {
            if (!empty($settings[$flag]) && (string) $settings[$flag] !== '0') {
                return true;
            }
        }

        return (bool) preg_match('/\b(admin|ucp|fax)\b/', $name);
    }

    private function isBuiltin(string $name): bool
    {
        return in_array($name, self::SKIP_NAMES, true);
    }
}
