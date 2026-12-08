<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class PeopleMapper
{
    /**
     * @param list<array<string, mixed>> $users
     * @param array<string, array<string, mixed>> $settingsByUser
     * @param list<array<string, mixed>> $directories
     * @param list<array<string, mixed>> $memberships
     * @param array<string, array<string, mixed>> $settingsByGroup
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(
        array $users,
        array $settingsByUser = [],
        array $directories = [],
        array $memberships = [],
        array $settingsByGroup = [],
    ): array
    {
        $out = [];
        $remoteDirs = [];
        foreach ($directories as $dir) {
            $id = (string) ($dir['id'] ?? '');
            $driver = strtolower((string) ($dir['driver'] ?? $dir['type'] ?? ''));
            if ($id !== '' && ($driver === 'ad' || $driver === 'ldap' || $driver === 'openldap')) {
                $remoteDirs[$id] = true;
            }
        }
        $gidsByUser = [];
        foreach ($memberships as $row) {
            $uid = (string) ($row['uid'] ?? $row['user_id'] ?? '');
            $gid = (string) ($row['gid'] ?? $row['group_id'] ?? '');
            if ($uid !== '' && $gid !== '') {
                $gidsByUser[$uid][] = $gid;
            }
        }
        foreach ($users as $user) {
            $rawLogin = trim((string) ($user['username'] ?? ''));
            $username = strtolower($rawLogin);
            if ($username === '') {
                continue;
            }
            $display = trim((string) ($user['displayname'] ?? ''));
            if ($display === '') {
                $display = trim((string) ($user['fname'] ?? '') . ' ' . (string) ($user['lname'] ?? ''));
            }
            if ($display === '') {
                $display = $username;
            }
            $hash = (string) ($user['password'] ?? '');
            $keepHash = (bool) preg_match('/^\$2[ayb]\$/', $hash);
            $issues = [];
            $clean = strtolower(preg_replace('/[^a-z0-9._-]+/', '.', $rawLogin) ?? '');
            $clean = trim($clean, '.');
            if (preg_match('/^[a-z0-9._-]+$/', $username) !== 1) {
                $issues[] = [
                    'severity' => 'blocker',
                    'code' => 'invalid_login',
                    'field' => 'username',
                    'suggestion' => ['username' => $clean !== '' ? $clean : 'user.' . substr(sha1($rawLogin), 0, 6)],
                ];
            }
            if (!$keepHash && $hash !== '') {
                $issues[] = ['severity' => 'warning', 'code' => 'invite_password'];
            }
            $email = trim((string) ($user['email'] ?? ''));
            if ($email === '') {
                $issues[] = ['severity' => 'warning', 'code' => 'missing_email', 'field' => 'email'];
            }
            $uid = (string) ($user['id'] ?? '');
            $settings = $settingsByUser[$uid] ?? [];
            if (!empty($remoteDirs[(string) ($user['auth'] ?? $user['directory'] ?? '')])
                || strtolower((string) ($user['auth'] ?? '')) === 'directory') {
                $issues[] = ['severity' => 'warning', 'code' => 'remote_directory'];
            }
            $admin = $this->isAdmin($settings);
            if (!$admin) {
                foreach ($gidsByUser[$uid] ?? [] as $gid) {
                    if ($this->isAdmin($settingsByGroup[$gid] ?? [])) {
                        $admin = true;
                        break;
                    }
                }
            }
            $role = 'tenant_user';
            if ($admin) {
                $issues[] = [
                    'severity' => 'info',
                    'code' => 'propose_tenant_admin',
                    'suggestion' => ['role' => 'tenant_admin', 'default' => false],
                ];
            }
            $status = $issues === [] || !$this->hasBlocker($issues) ? 'new' : 'blocked';
            if ($this->hasBlocker($issues)) {
                $status = 'blocked';
            }
            $out[] = [
                'kind' => 'person',
                'natural_key' => 'login:' . $username,
                'payload' => [
                    'username' => $username,
                    'display_name' => $display,
                    'email' => $email !== '' ? $email : null,
                    'default_extension' => (string) ($user['default_extension'] ?? ''),
                    'password' => '',
                    'password_hash' => $keepHash ? $hash : null,
                    'role' => $role,
                    'source_id' => $uid,
                ],
                'status' => $status,
                'issues' => $issues,
            ];
            $out[] = [
                'kind' => 'person_role',
                'natural_key' => 'role:login:' . $username . ':' . $role,
                'payload' => [
                    'person_ref' => 'login:' . $username,
                    'role' => $role,
                ],
                'status' => $status === 'blocked' ? 'blocked' : 'new',
                'issues' => [],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function isAdmin(array $settings): bool
    {
        foreach (['pbx_admin', 'pbx_login'] as $flag) {
            if (!empty($settings[$flag]) && (string) $settings[$flag] !== '0') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $issues
     */
    private function hasBlocker(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? '') === 'blocker') {
                return true;
            }
        }

        return false;
    }
}
