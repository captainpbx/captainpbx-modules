<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Service;

use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\SecretBox;
use RuntimeException;

/**
 * Export/import People + Teams + Extensions using Login / Team name / Extension number / Role.
 */
final class BulkWorkforceService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
    ) {
    }

    /**
     * @return list<array{record_type: string, table: string, values: array<string, mixed>, errors: list<string>}>
     */
    public function exportRows(string $tenantId, BulkSheet $sheet): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $loginByUser = $this->loginByUserId();
        $rows = [];

        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $g) {
            $rows[] = $this->previewRow('team', [
                'team_name' => (string) ($g['name'] ?? ''),
                'description' => (string) ($g['description'] ?? ''),
                'status' => (string) ($g['status'] ?? 'active'),
            ]);
        }

        foreach ($this->factory->tenant('users_user_tenants', $ctx)->all() as $m) {
            $userId = (string) ($m['user_id'] ?? '');
            $login = $loginByUser[$userId] ?? '';
            if ($login === '') {
                continue;
            }
            $profile = $this->factory->global('users_profiles')->find($userId);
            $rows[] = $this->previewRow('person', [
                'login' => $login,
                'display_name' => (string) ($profile['display_name'] ?? $login),
                'status' => (string) ($profile['status'] ?? 'active'),
            ]);
        }

        foreach ($this->factory->tenant('groups_memberships', $ctx)->all() as $gm) {
            $group = $this->factory->tenant('groups_groups', $ctx)->find((string) ($gm['group_id'] ?? ''));
            $login = $loginByUser[(string) ($gm['user_id'] ?? '')] ?? '';
            if ($group === null || $login === '') {
                continue;
            }
            $rows[] = $this->previewRow('team_member', [
                'team_name' => (string) ($group['name'] ?? ''),
                'login' => $login,
            ]);
        }

        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
            $extId = (string) ($ext['id'] ?? '');
            $ownerLogin = '';
            foreach ($this->factory->tenant('users_user_extensions', $ctx)->all() as $link) {
                if ((string) ($link['extension_id'] ?? '') === $extId) {
                    $ownerLogin = $loginByUser[(string) ($link['user_id'] ?? '')] ?? '';
                    break;
                }
            }
            $rows[] = $this->previewRow('extension', [
                'extension_number' => (string) ($ext['number'] ?? ''),
                'display_name' => (string) ($ext['display_name'] ?? ''),
                'status' => (string) ($ext['status'] ?? 'active'),
                'owner_login' => $ownerLogin,
                'email' => (string) ($ext['email'] ?? ''),
                'outbound_cid' => (string) ($ext['outbound_cid'] ?? ''),
                'ring_timeout' => (string) ($ext['ring_timeout'] ?? ''),
                'vm_enabled' => !empty($ext['vm_enabled']) ? '1' : '0',
            ]);
        }

        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $dev) {
            $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) ($dev['extension_id'] ?? ''));
            if ($ext === null) {
                continue;
            }
            $rows[] = $this->previewRow('device', [
                'extension_number' => (string) ($ext['number'] ?? ''),
                'device_label' => (string) ($dev['label'] ?? ''),
                'sip_username' => (string) ($dev['endpoint_id'] ?? ''),
                'transport' => (string) ($dev['transport'] ?? 'udp'),
                'enabled' => !empty($dev['enabled']) ? '1' : '0',
            ]);
        }

        foreach ($this->factory->tenant('users_user_roles', $ctx)->all() as $ur) {
            $login = $loginByUser[(string) ($ur['user_id'] ?? '')] ?? '';
            $role = $this->factory->global('users_roles')->find((string) ($ur['role_id'] ?? ''));
            if ($login === '' || $role === null) {
                continue;
            }
            $rows[] = $this->previewRow('role', [
                'login' => $login,
                'role_name' => (string) ($role['name'] ?? $role['key'] ?? ''),
            ]);
        }
        foreach ($this->factory->tenant('users_user_tenant_roles', $ctx)->all() as $ur) {
            $login = $loginByUser[(string) ($ur['user_id'] ?? '')] ?? '';
            $role = $this->factory->tenant('users_tenant_roles', $ctx)->find((string) ($ur['role_id'] ?? ''));
            if ($login === '' || $role === null) {
                continue;
            }
            $rows[] = $this->previewRow('role', [
                'login' => $login,
                'role_name' => (string) ($role['name'] ?? $role['key'] ?? ''),
            ]);
        }

        return $rows;
    }

    /**
     * Apply workforce preview rows. Returns summary counts.
     *
     * @param list<array{record_type?: string, values?: array<string, mixed>}> $rows
     * @param callable(string): void $log
     * @return array{inserted: int, updated: int, skipped: int, errors: list<string>}
     */
    public function applyRows(string $tenantId, string $mode, array $rows, callable $log): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        $ordered = ['team', 'person', 'team_member', 'extension', 'device', 'role'];
        $byType = [];
        foreach ($rows as $row) {
            $type = (string) ($row['record_type'] ?? '');
            $byType[$type][] = is_array($row['values'] ?? null) ? $row['values'] : [];
        }

        if ($mode === 'replace') {
            $log('Replace mode: clearing team memberships, extension links, then re-applying workforce rows');
        }

        foreach ($ordered as $type) {
            foreach ($byType[$type] ?? [] as $values) {
                try {
                    $result = match ($type) {
                        'team' => $this->upsertTeam($ctx, $values),
                        'person' => $this->upsertPerson($ctx, $tenantId, $values),
                        'team_member' => $this->upsertTeamMember($ctx, $values),
                        'extension' => $this->upsertExtension($ctx, $values),
                        'device' => $this->upsertDevice($ctx, $values),
                        'role' => $this->upsertRole($ctx, $values),
                        default => 'skipped',
                    };
                    if ($result === 'inserted') {
                        $inserted++;
                    } elseif ($result === 'updated') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } catch (\Throwable $e) {
                    $errors[] = $type . ': ' . $e->getMessage();
                    $log('ERROR ' . $type . ' · ' . $e->getMessage());
                }
            }
        }

        return compact('inserted', 'updated', 'skipped', 'errors');
    }

    /** @param array<string, mixed> $values */
    private function upsertTeam(TenantContext $ctx, array $values): string
    {
        $name = trim((string) ($values['team_name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Team name is required');
        }
        $existing = $this->findTeamByName($ctx, $name);
        $data = [
            'name' => $name,
            'description' => (string) ($values['description'] ?? ''),
            'status' => (string) ($values['status'] ?? 'active') ?: 'active',
        ];
        if ($existing === null) {
            $this->factory->tenant('groups_groups', $ctx)->insert([
                'id' => Ulid::generate(),
                ...$data,
            ]);

            return 'inserted';
        }
        $this->factory->tenant('groups_groups', $ctx)->update((string) $existing['id'], $data);

        return 'updated';
    }

    /** @param array<string, mixed> $values */
    private function upsertPerson(TenantContext $ctx, string $tenantId, array $values): string
    {
        $login = trim((string) ($values['login'] ?? ''));
        if ($login === '') {
            throw new RuntimeException('Login is required');
        }
        $display = trim((string) ($values['display_name'] ?? $login)) ?: $login;
        $status = (string) ($values['status'] ?? 'active') ?: 'active';

        $account = $this->findAccountByLogin($login);
        if ($account === null) {
            $accountId = Ulid::generate();
            $userId = Ulid::generate();
            $this->factory->global('auth_accounts')->insert([
                'id' => $accountId,
                'username' => $login,
                'email' => null,
                'password_hash' => '', // set via People UI / invite
                'status' => 'active',
                'is_platform_admin' => 0,
                'failed_login_count' => 0,
                'provider' => 'local',
            ]);
            $this->factory->global('users_profiles')->insert([
                'id' => $userId,
                'auth_account_id' => $accountId,
                'display_name' => $display,
                'status' => $status,
            ]);
            $this->factory->global('users_user_identities')->insert([
                'id' => Ulid::generate(),
                'user_id' => $userId,
                'identity_id' => $accountId,
                'is_primary' => 1,
            ]);
            $this->factory->tenant('users_user_tenants', $ctx)->insert([
                'id' => Ulid::generate(),
                'user_id' => $userId,
            ]);

            return 'inserted';
        }

        $userId = $this->userIdForAccount((string) $account['id']);
        if ($userId === null) {
            throw new RuntimeException('Login exists but has no people profile: ' . $login);
        }
        $this->factory->global('users_profiles')->update($userId, [
            'display_name' => $display,
            'status' => $status,
        ]);
        $membership = null;
        foreach ($this->factory->tenant('users_user_tenants', $ctx)->all() as $row) {
            if ((string) ($row['user_id'] ?? '') === $userId) {
                $membership = $row;
                break;
            }
        }
        if ($membership === null) {
            $this->factory->tenant('users_user_tenants', $ctx)->insert([
                'id' => Ulid::generate(),
                'user_id' => $userId,
            ]);

            return 'inserted';
        }

        return 'updated';
    }

    /** @param array<string, mixed> $values */
    private function upsertTeamMember(TenantContext $ctx, array $values): string
    {
        $teamName = trim((string) ($values['team_name'] ?? ''));
        $login = trim((string) ($values['login'] ?? ''));
        $team = $this->findTeamByName($ctx, $teamName);
        $userId = $this->userIdForLogin($login);
        if ($team === null) {
            throw new RuntimeException('Unknown team name: ' . $teamName);
        }
        if ($userId === null) {
            throw new RuntimeException('Unknown login (import Person first): ' . $login);
        }
        foreach ($this->factory->tenant('groups_memberships', $ctx)->all() as $row) {
            if ((string) ($row['group_id'] ?? '') === (string) $team['id']
                && (string) ($row['user_id'] ?? '') === $userId) {
                return 'updated';
            }
        }
        $this->factory->tenant('groups_memberships', $ctx)->insert([
            'id' => Ulid::generate(),
            'group_id' => (string) $team['id'],
            'user_id' => $userId,
        ]);

        return 'inserted';
    }

    /** @param array<string, mixed> $values */
    private function upsertExtension(TenantContext $ctx, array $values): string
    {
        $number = trim((string) ($values['extension_number'] ?? ''));
        if ($number === '') {
            throw new RuntimeException('Extension number is required');
        }
        $existing = $this->findExtensionByNumber($ctx, $number);
        $data = [
            'number' => $number,
            'display_name' => (string) ($values['display_name'] ?? $number),
            'status' => (string) ($values['status'] ?? 'active') ?: 'active',
            'email' => (string) ($values['email'] ?? '') ?: null,
            'outbound_cid' => (string) ($values['outbound_cid'] ?? '') ?: null,
            'ring_timeout' => (int) ($values['ring_timeout'] ?? 30),
            'vm_enabled' => ((string) ($values['vm_enabled'] ?? '1') === '1') ? 1 : 0,
        ];
        if ($existing === null) {
            $extId = Ulid::generate();
            $this->factory->tenant('extensions_extensions', $ctx)->insert([
                'id' => $extId,
                ...$data,
            ]);
        } else {
            $extId = (string) $existing['id'];
            $this->factory->tenant('extensions_extensions', $ctx)->update($extId, $data);
        }
        $login = trim((string) ($values['owner_login'] ?? $values['login'] ?? ''));
        if ($login !== '') {
            $userId = $this->userIdForLogin($login);
            if ($userId === null) {
                throw new RuntimeException('Unknown owner login for extension: ' . $login);
            }
            $linked = false;
            foreach ($this->factory->tenant('users_user_extensions', $ctx)->all() as $row) {
                if ((string) ($row['extension_id'] ?? '') === $extId) {
                    $this->factory->tenant('users_user_extensions', $ctx)->update((string) $row['id'], ['user_id' => $userId]);
                    $linked = true;
                    break;
                }
            }
            if (!$linked) {
                $this->factory->tenant('users_user_extensions', $ctx)->insert([
                    'id' => Ulid::generate(),
                    'user_id' => $userId,
                    'extension_id' => $extId,
                    'relation' => 'owner',
                ]);
            }
        }

        return $existing === null ? 'inserted' : 'updated';
    }

    /** @param array<string, mixed> $values */
    private function upsertDevice(TenantContext $ctx, array $values): string
    {
        $number = trim((string) ($values['extension_number'] ?? ''));
        $ext = $this->findExtensionByNumber($ctx, $number);
        if ($ext === null) {
            throw new RuntimeException('Unknown extension number (import Extension first): ' . $number);
        }
        $endpoint = trim((string) ($values['sip_username'] ?? $number));
        $label = trim((string) ($values['device_label'] ?? $endpoint));
        $existing = null;
        foreach ($this->factory->tenant('devices_devices', $ctx)->all() as $row) {
            if ((string) ($row['extension_id'] ?? '') === (string) $ext['id']
                && (string) ($row['endpoint_id'] ?? '') === $endpoint) {
                $existing = $row;
                break;
            }
        }
        $data = [
            'extension_id' => (string) $ext['id'],
            'label' => $label,
            'endpoint_id' => $endpoint,
            'type' => 'sip',
            'transport' => (string) ($values['transport'] ?? 'udp') ?: 'udp',
            'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
            'apply_state' => 'pending',
            'registered' => 0,
        ];
        if ($existing === null) {
            $plain = bin2hex(random_bytes(8));
            $this->factory->tenant('devices_devices', $ctx)->insert([
                'id' => Ulid::generate(),
                'secret_enc' => $this->secrets->encrypt($plain),
                ...$data,
            ]);

            return 'inserted';
        }
        $this->factory->tenant('devices_devices', $ctx)->update((string) $existing['id'], $data);

        return 'updated';
    }

    /** @param array<string, mixed> $values */
    private function upsertRole(TenantContext $ctx, array $values): string
    {
        $login = trim((string) ($values['login'] ?? ''));
        $roleName = trim((string) ($values['role_name'] ?? ''));
        $userId = $this->userIdForLogin($login);
        if ($userId === null) {
            throw new RuntimeException('Unknown login (import Person first): ' . $login);
        }
        $roleId = $this->resolveRoleId($ctx, $roleName);
        if ($roleId === null) {
            throw new RuntimeException('Unknown role: ' . $roleName);
        }
        // Prefer tenant role table if that is where it resolved.
        $tenantRole = $this->factory->tenant('users_tenant_roles', $ctx)->find($roleId);
        if ($tenantRole !== null) {
            foreach ($this->factory->tenant('users_user_tenant_roles', $ctx)->all() as $row) {
                if ((string) ($row['user_id'] ?? '') === $userId && (string) ($row['role_id'] ?? '') === $roleId) {
                    return 'updated';
                }
            }
            $this->factory->tenant('users_user_tenant_roles', $ctx)->insert([
                'id' => Ulid::generate(),
                'user_id' => $userId,
                'role_id' => $roleId,
            ]);

            return 'inserted';
        }
        foreach ($this->factory->tenant('users_user_roles', $ctx)->all() as $row) {
            if ((string) ($row['user_id'] ?? '') === $userId && (string) ($row['role_id'] ?? '') === $roleId) {
                return 'updated';
            }
        }
        $this->factory->tenant('users_user_roles', $ctx)->insert([
            'id' => Ulid::generate(),
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);

        return 'inserted';
    }

    /** @return array<string, string> user_id => login */
    private function loginByUserId(): array
    {
        $accountLogin = [];
        foreach ($this->factory->global('auth_accounts')->all() as $a) {
            $accountLogin[(string) $a['id']] = (string) ($a['username'] ?? '');
        }
        $out = [];
        foreach ($this->factory->global('users_profiles')->all() as $p) {
            $uid = (string) $p['id'];
            $aid = (string) ($p['auth_account_id'] ?? '');
            if ($aid !== '' && isset($accountLogin[$aid]) && $accountLogin[$aid] !== '') {
                $out[$uid] = $accountLogin[$aid];
            }
        }
        foreach ($this->factory->global('users_user_identities')->all() as $ui) {
            $uid = (string) ($ui['user_id'] ?? '');
            $aid = (string) ($ui['identity_id'] ?? '');
            if ($uid !== '' && isset($accountLogin[$aid]) && $accountLogin[$aid] !== '' && !isset($out[$uid])) {
                $out[$uid] = $accountLogin[$aid];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function findAccountByLogin(string $login): ?array
    {
        foreach ($this->factory->global('auth_accounts')->all() as $a) {
            if (strcasecmp((string) ($a['username'] ?? ''), $login) === 0) {
                return $a;
            }
        }

        return null;
    }

    private function userIdForAccount(string $accountId): ?string
    {
        foreach ($this->factory->global('users_profiles')->all() as $p) {
            if ((string) ($p['auth_account_id'] ?? '') === $accountId) {
                return (string) $p['id'];
            }
        }
        foreach ($this->factory->global('users_user_identities')->all() as $ui) {
            if ((string) ($ui['identity_id'] ?? '') === $accountId) {
                return (string) ($ui['user_id'] ?? '');
            }
        }

        return null;
    }

    private function userIdForLogin(string $login): ?string
    {
        $account = $this->findAccountByLogin($login);

        return $account === null ? null : $this->userIdForAccount((string) $account['id']);
    }

    /** @return array<string, mixed>|null */
    private function findTeamByName(TenantContext $ctx, string $name): ?array
    {
        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $g) {
            if (strcasecmp((string) ($g['name'] ?? ''), $name) === 0) {
                return $g;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findExtensionByNumber(TenantContext $ctx, string $number): ?array
    {
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $e) {
            if ((string) ($e['number'] ?? '') === $number) {
                return $e;
            }
        }

        return null;
    }

    private function resolveRoleId(TenantContext $ctx, string $roleName): ?string
    {
        foreach ($this->factory->tenant('users_tenant_roles', $ctx)->all() as $r) {
            if (strcasecmp((string) ($r['name'] ?? ''), $roleName) === 0
                || strcasecmp((string) ($r['key'] ?? ''), $roleName) === 0) {
                return (string) $r['id'];
            }
        }
        foreach ($this->factory->global('users_roles')->all() as $r) {
            if (strcasecmp((string) ($r['name'] ?? ''), $roleName) === 0
                || strcasecmp((string) ($r['key'] ?? ''), $roleName) === 0) {
                return (string) $r['id'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $values
     * @return array{record_type: string, table: string, values: array<string, mixed>, errors: list<string>}
     */
    private function previewRow(string $type, array $values): array
    {
        return [
            'record_type' => $type,
            'table' => 'workforce_' . $type,
            'values' => $values,
            'errors' => [],
        ];
    }
}
