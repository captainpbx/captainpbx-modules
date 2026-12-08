<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\Modules\Directory\Service\ContactRef;

final class FavoritesMapper
{
    /**
     * @param list<array<string, mixed>> $favorites
     * @param list<array<string, mixed>> $speeddials
     * @param list<array<string, mixed>> $entries
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $desks
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $contacts
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $teams
     * @param list<array<string, mixed>> $layouts
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(
        array $favorites,
        array $speeddials,
        array $entries,
        array $people,
        array $desks,
        array $contacts,
        array $teams = [],
        array $layouts = [],
    ): array {
        $peopleByUid = [];
        $peopleKeys = [];
        foreach ($people as $item) {
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $nk = (string) $item['natural_key'];
            $peopleKeys[] = $nk;
            $uid = (string) ($item['payload']['source_id'] ?? '');
            if ($uid !== '') {
                $peopleByUid[$uid] = $nk;
            }
            $login = strtolower((string) ($item['payload']['username'] ?? ''));
            if ($login !== '') {
                $peopleByUid[$login] = $nk;
            }
            $sid = (string) ($item['payload']['source_uid'] ?? $item['payload']['uid'] ?? '');
            if ($sid !== '') {
                $peopleByUid[$sid] = $nk;
            }
        }
        $deskByNumber = [];
        $deskKeys = [];
        foreach ($desks as $item) {
            if (($item['kind'] ?? '') !== 'extension') {
                continue;
            }
            $n = trim((string) ($item['payload']['number'] ?? ''));
            if ($n !== '') {
                $deskByNumber[$n] = (string) $item['natural_key'];
                $deskKeys[] = (string) $item['natural_key'];
            }
        }
        $contactByEntry = [];
        foreach ($contacts as $item) {
            if (($item['kind'] ?? '') !== 'contact' || ($item['status'] ?? '') === 'skip') {
                continue;
            }
            $eid = (string) ($item['payload']['source_id'] ?? '');
            if ($eid !== '') {
                $contactByEntry[$eid] = (string) $item['natural_key'];
            }
        }
        $entryNumber = [];
        foreach ($entries as $entry) {
            $eid = (string) ($entry['id'] ?? '');
            $num = trim((string) ($entry['phone_1_number'] ?? $entry['number'] ?? ''));
            if ($eid !== '' && $num !== '') {
                $entryNumber[$eid] = $num;
            }
        }
        $entriesById = [];
        foreach ($entries as $entry) {
            $eid = (string) ($entry['id'] ?? '');
            if ($eid !== '') {
                $entriesById[$eid] = $entry;
            }
        }
        $deskByPerson = [];
        foreach (array_merge($people, $desks) as $item) {
            if (($item['kind'] ?? '') === 'person_extension_link') {
                $pref = (string) ($item['payload']['person_ref'] ?? '');
                $eref = (string) ($item['payload']['extension_ref'] ?? '');
                if ($pref !== '' && $eref !== '') {
                    $deskByPerson[$pref] = $eref;
                }
            }
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $def = trim((string) ($item['payload']['default_extension'] ?? ''));
            if ($def !== '' && isset($deskByNumber[$def])) {
                $deskByPerson[(string) $item['natural_key']] = $deskByNumber[$def];
            }
        }
        $out = [];
        $perUser = [];
        $sort = [];
        $had = false;
        $ownerResolved = false;
        foreach ($favorites as $row) {
            $ids = $row['contact_ids'] ?? $row['contacts'] ?? [];
            if (is_string($ids)) {
                $decoded = json_decode($ids, true);
                $ids = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($ids)) {
                continue;
            }
            $uid = (string) ($row['user'] ?? $row['uid'] ?? $row['username'] ?? '');
            if ($uid === '') {
                $uid = (string) ($row['id'] ?? '');
            }
            $person = $peopleByUid[$uid] ?? '';
            if ($person === '' && $uid !== '') {
                $out[] = $this->item(
                    'favorite',
                    'fav:skip:' . ($row['id'] ?? $uid),
                    ['source_id' => (string) ($row['id'] ?? ''), 'list_name' => (string) ($row['list_name'] ?? '')],
                    'skip',
                    [['severity' => 'warning', 'code' => 'unresolved_favorite_person', 'field' => 'person_ref']],
                );
                continue;
            }
            if ($person === '') {
                $out[] = $this->item(
                    'favorite',
                    'fav:list:' . (string) ($row['id'] ?? ''),
                    ['source_id' => (string) ($row['id'] ?? ''), 'list_name' => (string) ($row['list_name'] ?? '')],
                    'skip',
                    [['severity' => 'warning', 'code' => 'favorites_list_no_owner', 'field' => 'person_ref']],
                );
                continue;
            }
            $ownerResolved = true;
            foreach ($ids as $cid) {
                if (is_array($cid)) {
                    $cid = $cid['id'] ?? $cid['entryid'] ?? '';
                }
                $cid = (string) $cid;
                $had = true;
                $resolved = $this->resolve(
                    $cid,
                    $contactByEntry,
                    $deskByNumber,
                    $entryNumber,
                    $entriesById,
                    $peopleByUid,
                    $deskByPerson,
                );
                $order = $sort[$person] ?? 0;
                $sort[$person] = $order + 1;
                $perUser[$person] = ($perUser[$person] ?? 0) + 1;
                $issues = [];
                $status = 'new';
                if ($resolved === null) {
                    $status = 'skip';
                    $issues[] = ['severity' => 'warning', 'code' => 'unresolved_favorite_ref', 'field' => 'ref_key'];
                }
                if (($perUser[$person] ?? 0) > Module::FAVORITES_HARD) {
                    $status = 'skip';
                    $issues[] = ['severity' => 'warning', 'code' => 'favorites_cap', 'field' => 'sort_order', 'message_params' => ['max' => Module::FAVORITES_HARD]];
                }
                $out[] = $this->item(
                    'favorite',
                    'fav:' . $person . ':' . ($resolved['kind'] ?? 'x') . ':' . $cid,
                    [
                        'person_ref' => $person,
                        'ref_kind' => $resolved['kind'] ?? ContactRef::KIND_CONTACT,
                        'ref_key' => $resolved['key'] ?? $cid,
                        'sort_order' => $order,
                        'list_name' => (string) ($row['list_name'] ?? ''),
                    ],
                    $status,
                    $issues,
                );
            }
        }
        $speed = $speeddials;
        foreach ($entries as $entry) {
            for ($i = 1; $i <= 17; $i++) {
                $code = trim((string) ($entry['phone_' . $i . '_speeddial'] ?? ''));
                $num = trim((string) ($entry['phone_' . $i . '_number'] ?? ''));
                if ($code === '' || $num === '') {
                    continue;
                }
                $speed[] = [
                    'uid' => (string) ($entry['user'] ?? $entry['uid'] ?? ''),
                    'entryid' => (string) ($entry['id'] ?? ''),
                    'speeddial' => $code,
                    'number' => $num,
                ];
            }
        }
        usort($speed, static function (array $a, array $b): int {
            return ((int) ($a['speeddial'] ?? $a['code'] ?? 0)) <=> ((int) ($b['speeddial'] ?? $b['code'] ?? 0));
        });
        foreach ($speed as $row) {
            $uid = (string) ($row['uid'] ?? $row['user'] ?? '');
            $person = $peopleByUid[$uid] ?? '';
            $eid = (string) ($row['entryid'] ?? $row['entry_id'] ?? '');
            $num = trim((string) ($row['number'] ?? ''));
            $code = (string) ($row['speeddial'] ?? $row['code'] ?? '');
            $resolved = null;
            if ($eid !== '' && isset($contactByEntry[$eid])) {
                $resolved = ['kind' => ContactRef::KIND_CONTACT, 'key' => $contactByEntry[$eid]];
            } elseif ($num !== '' && isset($deskByNumber[$num])) {
                $resolved = ['kind' => ContactRef::KIND_EXTENSION, 'key' => $deskByNumber[$num]];
            } elseif ($eid !== '') {
                $resolved = $this->resolve(
                    $eid,
                    $contactByEntry,
                    $deskByNumber,
                    $entryNumber,
                    $entriesById,
                    $peopleByUid,
                    $deskByPerson,
                );
            }
            if ($person === '') {
                $out[] = $this->item(
                    'favorite',
                    'fav:sd:' . $eid . ':' . $code,
                    ['speed_dial' => $code],
                    'skip',
                    [['severity' => 'warning', 'code' => 'unresolved_favorite_person', 'field' => 'person_ref']],
                );
                continue;
            }
            $had = true;
            $order = $sort[$person] ?? 0;
            $sort[$person] = $order + 1;
            $issues = [['severity' => 'info', 'code' => 'speed_dial_code', 'field' => 'sort_order', 'message_params' => ['code' => $code]]];
            $status = 'new';
            if ($resolved === null) {
                $status = 'skip';
                $issues[] = ['severity' => 'warning', 'code' => 'unresolved_favorite_ref', 'field' => 'ref_key'];
            }
            $out[] = $this->item(
                'favorite',
                'fav:' . $person . ':sd:' . $code . ':' . ($eid !== '' ? $eid : $num),
                [
                    'person_ref' => $person,
                    'ref_kind' => $resolved['kind'] ?? ContactRef::KIND_CONTACT,
                    'ref_key' => $resolved['key'] ?? '',
                    'sort_order' => $order,
                    'speed_dial' => $code,
                ],
                $status,
                $issues,
            );
        }
        foreach ($layouts as $row) {
            $had = true;
            $out[] = $this->item(
                'favorite',
                'fav:layout:' . (string) ($row['id'] ?? spl_object_id((object) $row)),
                ['source' => 'layout', 'keys' => $row],
                'skip',
                [['severity' => 'info', 'code' => 'phone_layout_suggestion', 'field' => 'sort_order']],
            );
        }
        foreach ($perUser as $person => $count) {
            $deskRefs = 0;
            foreach ($out as $item) {
                if (($item['kind'] ?? '') !== 'favorite' || ($item['payload']['person_ref'] ?? '') !== $person) {
                    continue;
                }
                if (($item['payload']['ref_kind'] ?? '') === ContactRef::KIND_EXTENSION && ($item['status'] ?? '') !== 'skip') {
                    $deskRefs++;
                }
            }
            if ($deskRefs > Module::FAVORITES_BLF_SLICE) {
                $out[] = $this->item(
                    'favorite',
                    'fav:warn:' . $person,
                    ['person_ref' => $person, 'desk_refs' => $deskRefs],
                    'skip',
                    [['severity' => 'warning', 'code' => 'favorites_lamp_budget', 'field' => 'sort_order', 'message_params' => ['n' => $deskRefs, 'lamps' => Module::FAVORITES_BLF_SLICE]]],
                );
            }
        }
        if (!$ownerResolved) {
            $deskSlice = array_slice($deskKeys, 0, Module::STARTER_OFFICE_MAX);
            $out[] = $this->item(
                'contact_list',
                'list:starter:office',
                [
                    'source_id' => 'starter:office',
                    'name' => 'Office starter',
                    'list_type' => 'favorites_template',
                    'is_starter' => true,
                    'starter_kind' => 'office',
                    'member_keys' => $deskSlice,
                    'member_kind' => ContactRef::KIND_EXTENSION,
                ],
                'new',
                [['severity' => 'info', 'code' => 'starter_office', 'field' => 'name', 'suggestion' => ['accept' => true, 'limit' => Module::STARTER_OFFICE_MAX]]],
            );
            foreach ($teams as $team) {
                if (($team['kind'] ?? '') !== 'team' || ($team['status'] ?? '') === 'skip') {
                    continue;
                }
                $out[] = $this->item(
                    'contact_list',
                    'list:starter:team:' . $team['natural_key'],
                    [
                        'source_id' => 'starter:team:' . $team['natural_key'],
                        'name' => trim((string) ($team['payload']['name'] ?? 'Team')) . ' starter',
                        'list_type' => 'favorites_template',
                        'is_starter' => true,
                        'starter_kind' => 'team',
                        'team_ref' => (string) $team['natural_key'],
                        'member_keys' => array_slice($deskKeys, 0, Module::STARTER_TEAM_MAX),
                        'member_kind' => ContactRef::KIND_EXTENSION,
                    ],
                    'new',
                    [['severity' => 'info', 'code' => 'starter_team', 'field' => 'name', 'suggestion' => ['accept' => true, 'limit' => Module::STARTER_TEAM_MAX]]],
                );
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $contactByEntry
     * @param array<string, string> $deskByNumber
     * @param array<string, string> $entryNumber
     * @param array<string, array<string, mixed>> $entriesById
     * @param array<string, string> $peopleByUid
     * @param array<string, string> $deskByPerson
     * @return array{kind: string, key: string}|null
     */
    private function resolve(
        string $cid,
        array $contactByEntry,
        array $deskByNumber,
        array $entryNumber,
        array $entriesById = [],
        array $peopleByUid = [],
        array $deskByPerson = [],
    ): ?array {
        $entry = $entriesById[$cid] ?? null;
        if (is_array($entry) && $this->entryIsInternal($entry)) {
            $uid = (string) ($entry['user'] ?? $entry['uid'] ?? '');
            $person = $peopleByUid[$uid] ?? '';
            if ($person !== '' && isset($deskByPerson[$person])) {
                return ['kind' => ContactRef::KIND_EXTENSION, 'key' => $deskByPerson[$person]];
            }
        }
        if (isset($contactByEntry[$cid])) {
            return ['kind' => ContactRef::KIND_CONTACT, 'key' => $contactByEntry[$cid]];
        }
        if (isset($deskByNumber[$cid])) {
            return ['kind' => ContactRef::KIND_EXTENSION, 'key' => $deskByNumber[$cid]];
        }
        if (isset($entryNumber[$cid], $deskByNumber[$entryNumber[$cid]])) {
            return ['kind' => ContactRef::KIND_EXTENSION, 'key' => $deskByNumber[$entryNumber[$cid]]];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function entryIsInternal(array $entry): bool
    {
        $t = strtolower(trim((string) ($entry['grouptype'] ?? $entry['type'] ?? '')));
        if ($t === 'private' || $t === '2' || $t === 'external' || $t === '1') {
            return false;
        }
        if ($t === 'internal' || $t === '0') {
            return true;
        }
        if (trim((string) ($entry['user'] ?? $entry['uid'] ?? '')) !== '') {
            return true;
        }
        for ($i = 1; $i <= 17; $i++) {
            $linked = trim((string) ($entry['phone_' . $i . '_extension'] ?? ''));
            if ($linked !== '' && $linked !== '0') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $kind, string $naturalKey, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => $kind,
            'natural_key' => $naturalKey,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
