<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class IdentityLinks
{
    /**
     * @param list<array<string, mixed>> $peopleItems
     * @param list<array<string, mixed>> $deskItems
     * @param list<array<string, mixed>> $teamItems
     * @param list<array<string, mixed>> $memberships
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function links(array $peopleItems, array $deskItems, array $teamItems, array $memberships): array
    {
        $peopleByLogin = [];
        $peopleByExt = [];
        $peopleByEmail = [];
        foreach ($peopleItems as $item) {
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $p = $item['payload'];
            $login = (string) ($p['username'] ?? '');
            $peopleByLogin[$login] = $item;
            $def = trim((string) ($p['default_extension'] ?? ''));
            if ($def !== '' && $def !== 'none' && $def !== '0') {
                $peopleByExt[$def] = $item;
            }
            if ($login !== '' && preg_match('/^[0-9]{3,8}$/', $login) === 1) {
                $peopleByExt[$login] = $peopleByExt[$login] ?? $item;
            }
            $email = strtolower(trim((string) ($p['email'] ?? '')));
            if ($email !== '') {
                $peopleByEmail[$email][] = $item;
            }
        }
        $out = [];
        $claimed = [];
        foreach ($deskItems as $desk) {
            if (($desk['kind'] ?? '') !== 'extension') {
                continue;
            }
            $number = (string) ($desk['payload']['number'] ?? '');
            $person = $peopleByExt[$number] ?? null;
            $issues = [];
            if ($person === null) {
                $email = strtolower(trim((string) ($desk['payload']['email'] ?? '')));
                if ($email !== '' && isset($peopleByEmail[$email]) && count($peopleByEmail[$email]) === 1) {
                    $issues[] = [
                        'severity' => 'info',
                        'code' => 'email_owner_suggestion',
                        'suggestion' => ['person_ref' => $peopleByEmail[$email][0]['natural_key']],
                    ];
                }
                $login = $number;
                $out[] = [
                    'kind' => 'person',
                    'natural_key' => 'login:' . $login,
                    'payload' => [
                        'username' => $login,
                        'display_name' => (string) ($desk['payload']['display_name'] ?? $number),
                        'email' => $desk['payload']['email'] ?? null,
                        'password' => '',
                        'role' => 'tenant_user',
                        'suggested_from_desk' => true,
                    ],
                    'status' => 'new',
                    'issues' => array_merge($issues, [
                        ['severity' => 'info', 'code' => 'desk_without_login', 'suggestion' => ['create_person' => true, 'default' => true]],
                    ]),
                ];
                $person = ['natural_key' => 'login:' . $login, 'payload' => ['username' => $login]];
            }
            $pref = (string) ($person['payload']['username'] ?? '');
            if ($pref !== '' && !isset($claimed[$number])) {
                $claimed[$number] = true;
                $out[] = [
                    'kind' => 'person_extension_link',
                    'natural_key' => 'link:login:' . $pref . ':number:' . $number,
                    'payload' => [
                        'person_ref' => 'login:' . $pref,
                        'extension_ref' => 'number:' . $number,
                        'relation' => 'owner',
                    ],
                    'status' => 'new',
                    'issues' => $issues,
                ];
            }
        }
        $teamsBySource = [];
        foreach ($teamItems as $team) {
            if (($team['kind'] ?? '') !== 'team' || ($team['status'] ?? '') === 'skip') {
                continue;
            }
            $sid = (string) ($team['payload']['source_id'] ?? '');
            if ($sid !== '') {
                $teamsBySource[$sid] = $team;
            }
        }
        $peopleBySource = [];
        foreach ($peopleItems as $item) {
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $sid = (string) ($item['payload']['source_id'] ?? '');
            if ($sid !== '') {
                $peopleBySource[$sid] = $item;
            }
        }
        foreach ($memberships as $row) {
            $gid = (string) ($row['gid'] ?? $row['group_id'] ?? '');
            $uid = (string) ($row['uid'] ?? $row['user_id'] ?? '');
            $team = $teamsBySource[$gid] ?? null;
            $person = $peopleBySource[$uid] ?? null;
            if ($team === null || $person === null) {
                continue;
            }
            $out[] = [
                'kind' => 'team_member',
                'natural_key' => 'member:' . $team['natural_key'] . ':' . $person['natural_key'],
                'payload' => [
                    'team_ref' => $team['natural_key'],
                    'person_ref' => $person['natural_key'],
                    'person_name' => (string) ($person['payload']['display_name'] ?? $person['payload']['username'] ?? ''),
                    'username' => (string) ($person['payload']['username'] ?? ''),
                    'group_name' => (string) ($team['payload']['name'] ?? ''),
                    'team_name' => (string) ($team['payload']['name'] ?? ''),
                ],
                'status' => 'new',
                'issues' => [],
            ];
        }

        return $out;
    }
}
