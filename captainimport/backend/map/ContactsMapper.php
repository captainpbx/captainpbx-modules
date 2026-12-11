<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class ContactsMapper
{
    public const MODE_NOTES = 'keep_notes';

    public const MODE_SPLIT = 'split';

    public const MODE_ROW = 'per_row';

    /**
     * @param list<array<string, mixed>> $groups
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $numbers
     * @param list<array<string, mixed>> $emails
     * @param array<string, array<string, mixed>> $userSettings
     * @param array<string, array<string, mixed>> $groupSettings
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $teams
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $desks
     * @param list<array<string, mixed>> $flat
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(
        array $groups,
        array $entries,
        array $numbers,
        array $emails,
        array $userSettings = [],
        array $groupSettings = [],
        array $people = [],
        array $teams = [],
        array $desks = [],
        string $extraMode = self::MODE_NOTES,
        bool $flattenPrivate = false,
        array $flat = [],
    ): array {
        $extNumbers = $this->deskNumbers($desks);
        $personByUid = $this->peopleBySource($people);
        $teamByName = [];
        foreach ($teams as $team) {
            if (($team['kind'] ?? '') !== 'team') {
                continue;
            }
            $teamByName[mb_strtolower((string) ($team['payload']['name'] ?? ''))] = (string) $team['natural_key'];
        }
        $visibility = $this->visibility($userSettings, $groupSettings, $personByUid, $teams);
        $numsByEntry = $this->indexByEntry($numbers, $entries);
        $mailsByEntry = [];
        foreach ($emails as $row) {
            $eid = (string) ($row['entryid'] ?? $row['entry_id'] ?? $row['id'] ?? '');
            if ($eid !== '') {
                $mailsByEntry[$eid][] = $row;
            }
        }
        $byGroup = [];
        foreach ($groups as $g) {
            $gid = (string) ($g['id'] ?? $g['groupid'] ?? '');
            if ($gid !== '') {
                $byGroup[$gid] = $g;
            }
        }
        $out = [];
        $seenScope = [];
        foreach ($groups as $group) {
            $gid = (string) ($group['id'] ?? $group['groupid'] ?? '');
            $gkind = $this->groupKind($group);
            $gname = trim((string) ($group['name'] ?? $group['groupname'] ?? $gid));
            if ($gkind === 'internal') {
                $staff = 0;
                $extras = [];
                foreach ($entries as $entry) {
                    if ((string) ($entry['groupid'] ?? $entry['group_id'] ?? '') !== $gid) {
                        continue;
                    }
                    $staff++;
                    $phones = $this->phones($entry, $numsByEntry);
                    $eid = $this->entryId($entry);
                    $sawDesk = false;
                    foreach ($phones as $phone) {
                        if (!empty($phone['desk_linked']) || isset($extNumbers[$phone['number']])) {
                            $sawDesk = true;
                            continue;
                        }
                        $extras[] = ['entry' => $entry, 'phone' => $phone, 'eid' => $eid];
                    }
                    if ($sawDesk) {
                        $out[] = $this->staffDuplicate($entry, $eid);
                    }
                }
                if ($staff > 0 || $extras !== []) {
                    $out[] = $this->item(
                        'contact_list',
                        'list:internal:' . $gid,
                        ['source_id' => 'internal:' . $gid, 'name' => $gname, 'list_type' => 'shared', 'count' => $staff],
                        'skip',
                        [['severity' => 'info', 'code' => 'internal_group_skipped', 'field' => 'name', 'message_params' => ['n' => $staff]]],
                    );
                }
                foreach ($extras as $extra) {
                    $person = $this->guessPerson($extra['entry'], $personByUid);
                    $out[] = $this->item(
                        'contact',
                        'contact:extra:' . $extra['eid'] . ':' . $extra['phone']['number'],
                        [
                            'source_id' => 'extra:' . $extra['eid'],
                            'name' => $this->entryName($extra['entry']),
                            'primary_number' => $extra['phone']['number'],
                            'kind' => 'external',
                            'owner_ref' => $person,
                            'suggested_mobile' => true,
                        ],
                        'skip',
                        [['severity' => 'info', 'code' => 'extra_internal_number', 'field' => 'primary_number', 'suggestion' => ['person_ref' => $person]]],
                    );
                }
                continue;
            }
            $ownerUid = (string) ($group['owner'] ?? $group['ownerid'] ?? $group['uid'] ?? '');
            $ownerRef = $personByUid[$ownerUid] ?? null;
            $nameMatch = null;
            $guessedOwner = false;
            if ($gkind === 'private' && $ownerRef === null) {
                // One person whose name matches the list name: use them as the owner (changeable on the step).
                $nameMatch = $this->ownerFromGroupName($gname, $people);
                if ($nameMatch !== null) {
                    $ownerRef = $nameMatch;
                    $guessedOwner = true;
                }
            }
            if ($gkind === 'private' && $ownerRef === null) {
                $out[] = $this->item(
                    'contact_list',
                    'list:private:' . $gid,
                    ['source_id' => 'group:' . $gid, 'name' => $gname, 'list_type' => 'private', 'owner_uid' => $ownerUid],
                    'skip',
                    $this->pickOwnerIssues($nameMatch),
                );
            }
            $memberKeys = [];
            $groupContacts = [];
            foreach ($entries as $entry) {
                if ((string) ($entry['groupid'] ?? $entry['group_id'] ?? '') !== $gid) {
                    continue;
                }
                $eid = $this->stableEntryId($entry, $gname);
                $phones = $this->phones($entry, $numsByEntry);
                $usable = [];
                $notesBits = $this->noteBits($entry);
                $faxOnly = true;
                foreach ($phones as $phone) {
                    if ($phone['fax']) {
                        $notesBits[] = 'Fax: ' . $phone['number'];
                        continue;
                    }
                    $faxOnly = false;
                    if (!empty($phone['desk_linked']) || isset($extNumbers[$phone['number']])) {
                        $out[] = $this->item(
                            'contact',
                            'contact:' . $eid,
                            [
                                'source_id' => $eid,
                                'name' => $this->entryName($entry),
                                'primary_number' => $phone['number'],
                                'kind' => $gkind === 'private' ? 'private' : 'external',
                            ],
                            'skip',
                            [['severity' => 'info', 'code' => 'staff_duplicate', 'field' => 'primary_number']],
                        );
                        continue 2;
                    }
                    $usable[] = $phone;
                }
                if ($usable === []) {
                    if ($faxOnly && $phones !== []) {
                        $out[] = $this->item(
                            'contact',
                            'contact:' . $eid,
                            ['source_id' => $eid, 'name' => $this->entryName($entry), 'kind' => $gkind === 'private' ? 'private' : 'external'],
                            'skip',
                            [['severity' => 'info', 'code' => 'fax_only', 'field' => 'primary_number']],
                        );
                    }
                    continue;
                }
                $mail = $this->firstEmail($entry, $mailsByEntry[$eid] ?? []);
                $issues = [];
                if (!empty($entry['image']) || !empty($entry['imageurl']) || !empty($entry['picture'])) {
                    $issues[] = ['severity' => 'info', 'code' => 'image_skipped', 'field' => 'image'];
                }
                if (!empty($entry['xmpp']) || !empty($entry['jabber'])) {
                    $issues[] = ['severity' => 'info', 'code' => 'xmpp_skipped', 'field' => 'xmpp'];
                }
                $mode = $extraMode;
                if ($mode === self::MODE_ROW && count($usable) > 2) {
                    $issues[] = ['severity' => 'info', 'code' => 'extra_numbers', 'field' => 'primary_number', 'suggestion' => ['choices' => [self::MODE_NOTES, self::MODE_SPLIT]]];
                    $mode = self::MODE_NOTES;
                }
                $slices = $this->slices($usable, $this->entryName($entry), $mode, $notesBits);
                foreach ($slices as $i => $slice) {
                    $nk = 'contact:' . $eid . ($i > 0 ? ':' . $i : '');
                    $scope = ($gkind === 'private' ? 'p:' . ($ownerRef ?? $ownerUid) : 'e:' . $gid)
                        . '|' . mb_strtolower($slice['name']) . '|' . $slice['primary_number'];
                    $status = 'new';
                    $merged = isset($seenScope[$scope]);
                    if ($merged) {
                        $issues[] = ['severity' => 'info', 'code' => 'merge', 'field' => 'name'];
                        $status = 'skip';
                    } else {
                        $seenScope[$scope] = $nk;
                    }
                    $payload = [
                        'source_id' => $eid . ($i > 0 ? ':' . $i : ''),
                        'name' => $slice['name'],
                        'primary_number' => $slice['primary_number'],
                        'secondary_number' => $slice['secondary_number'],
                        'email' => $mail,
                        'organization' => trim((string) ($entry['company'] ?? $entry['organization'] ?? '')),
                        'notes' => $slice['notes'],
                        'kind' => $gkind === 'private' ? 'private' : 'external',
                    ];
                    if ($gkind === 'private') {
                        $payload['owner_ref'] = $ownerRef;
                        if ($guessedOwner) {
                            $issues[] = ['severity' => 'info', 'code' => 'owner_from_list_name', 'field' => 'owner_ref', 'suggestion' => ['owner_ref' => $ownerRef]];
                        }
                    }
                    $teamKey = $teamByName[mb_strtolower($gname)] ?? '';
                    if ($gkind === 'external' && $teamKey !== '') {
                        $payload['team_ref'] = $teamKey;
                        $issues[] = ['severity' => 'info', 'code' => 'team_named_group', 'field' => 'team_ref', 'suggestion' => ['team_ref' => $teamKey]];
                    }
                    $ownerWaiting = $gkind === 'private' && $ownerRef === null && !$merged;
                    if ($ownerWaiting) {
                        $status = 'skip';
                        $payload['book_ref'] = 'list:private:' . $gid;
                        foreach ($this->pickOwnerIssues($nameMatch) as $ownerIssue) {
                            $issues[] = $ownerIssue;
                        }
                    }
                    $out[] = $this->item('contact', $nk, $payload, $status, $issues);
                    if ($status !== 'skip' || $ownerWaiting) {
                        $memberKeys[] = $nk;
                        $groupContacts[] = $nk;
                    }
                }
            }
            if ($gkind === 'external') {
                $listKey = 'list:group:' . $gid;
                $out[] = $this->item(
                    'contact_list',
                    $listKey,
                    [
                        'source_id' => 'group:' . $gid,
                        'name' => $gname,
                        'list_type' => 'shared',
                        'visibility' => ($visibility[$gid]['kind'] ?? 'all') === 'all' ? 'all' : 'restricted',
                        'member_keys' => $memberKeys,
                        'member_kind' => 'contact',
                        'team_ref' => $teamByName[mb_strtolower($gname)] ?? null,
                    ],
                    'new',
                    [],
                );
                $vis = $visibility[$gid] ?? ['kind' => 'all', 'subjects' => []];
                if (($vis['kind'] ?? 'all') === 'all' || $vis['subjects'] === []) {
                    $out[] = $this->item(
                        'list_acl',
                        'acl:' . $listKey . ':all:',
                        ['list_ref' => $listKey, 'subject_kind' => 'all'],
                        'new',
                        [],
                    );
                } else {
                    foreach ($vis['subjects'] as $sub) {
                        $out[] = $this->item(
                            'list_acl',
                            'acl:' . $listKey . ':' . $sub['kind'] . ':' . $sub['ref'],
                            ['list_ref' => $listKey, 'subject_kind' => $sub['kind'], 'subject_ref' => $sub['ref']],
                            'new',
                            [],
                        );
                    }
                }
            }
            if ($gkind === 'private' && $ownerRef !== null && !$flattenPrivate) {
                $out[] = $this->item(
                    'contact_list',
                    'list:group:' . $gid,
                    [
                        'source_id' => 'group:' . $gid,
                        'name' => $gname,
                        'list_type' => 'private',
                        'owner_ref' => $ownerRef,
                        'member_keys' => $memberKeys,
                        'member_kind' => 'contact',
                    ],
                    'new',
                    [],
                );
            }
            if ($gkind === 'private' && $ownerRef === null && !$flattenPrivate) {
                foreach ($out as $i => $item) {
                    if ($item['natural_key'] === 'list:private:' . $gid) {
                        $out[$i]['payload']['member_keys'] = $memberKeys;
                        $out[$i]['payload']['member_kind'] = 'contact';
                    }
                }
            }
            if ($gkind === 'private' && $flattenPrivate && $ownerRef !== null && $groupContacts !== []) {
                $flatKey = 'list:private-flat:' . $ownerRef;
                $found = false;
                foreach ($out as $i => $item) {
                    if ($item['natural_key'] === $flatKey) {
                        $out[$i]['payload']['member_keys'] = array_values(array_unique(array_merge(
                            $out[$i]['payload']['member_keys'] ?? [],
                            $groupContacts,
                        )));
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $out[] = $this->item(
                        'contact_list',
                        $flatKey,
                        [
                            'source_id' => 'flat:' . $ownerUid,
                            'name' => 'Personal',
                            'list_type' => 'private',
                            'owner_ref' => $ownerRef,
                            'member_keys' => $groupContacts,
                            'member_kind' => 'contact',
                        ],
                        'new',
                        [['severity' => 'info', 'code' => 'private_lists_flattened', 'field' => 'name']],
                    );
                }
            }
        }
        foreach ($this->mapFlat(
            $flat,
            $groups,
            $people,
            $personByUid,
            $teamByName,
            $extNumbers,
            $numsByEntry,
            $mailsByEntry,
            $extraMode,
            $flattenPrivate,
            $seenScope,
        ) as $item) {
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $group
     */
    public function groupKind(array $group): string
    {
        $t = strtolower(trim((string) ($group['type'] ?? $group['group_type'] ?? '')));
        if ($t === 'internal' || $t === '0') {
            return 'internal';
        }
        if ($t === 'private' || $t === '2') {
            return 'private';
        }
        if ($t === 'external' || $t === '1') {
            return 'external';
        }
        $owner = trim((string) ($group['owner'] ?? $group['ownerid'] ?? ''));
        if ($owner !== '' && $owner !== '-1' && $owner !== '0') {
            return 'private';
        }

        return 'external';
    }

    /**
     * @param list<array<string, mixed>> $flat
     * @param list<array<string, mixed>> $groups
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     * @param array<string, string> $personByUid
     * @param array<string, string> $teamByName
     * @param array<string, true> $extNumbers
     * @param array<string, list<array<string, mixed>>> $numsByEntry
     * @param array<string, list<array<string, mixed>>> $mailsByEntry
     * @param array<string, string> $seenScope
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function mapFlat(
        array $flat,
        array $groups,
        array $people,
        array $personByUid,
        array $teamByName,
        array $extNumbers,
        array $numsByEntry,
        array $mailsByEntry,
        string $extraMode,
        bool $flattenPrivate,
        array &$seenScope,
    ): array {
        if ($flat === []) {
            return [];
        }
        $byId = [];
        foreach ($groups as $g) {
            $id = (string) ($g['id'] ?? $g['groupid'] ?? '');
            if ($id !== '') {
                $byId[$id] = $g;
            }
        }
        $buckets = [];
        foreach ($flat as $entry) {
            $gid = (string) ($entry['groupid'] ?? $entry['group_id'] ?? '');
            $parent = $gid !== '' ? ($byId[$gid] ?? []) : [];
            $gname = trim((string) ($entry['groupname'] ?? $parent['name'] ?? $parent['groupname'] ?? ''));
            $gtype = strtolower(trim((string) ($entry['grouptype'] ?? $entry['type'] ?? $parent['type'] ?? $parent['group_type'] ?? '')));
            $key = mb_strtolower($gname) . "\0" . $gtype;
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'name' => $gname !== '' ? $gname : trim((string) ($parent['name'] ?? 'Contacts')),
                    'type' => $gtype,
                    'owner' => (string) ($parent['owner'] ?? $parent['ownerid'] ?? $entry['owner'] ?? $entry['user'] ?? ''),
                    'gid' => $gid !== '' ? $gid : $key,
                    'entries' => [],
                ];
            }
            $buckets[$key]['entries'][] = $entry;
        }
        $out = [];
        foreach ($buckets as $bucket) {
            $gkind = $this->flatKind((string) $bucket['type']);
            $gname = (string) $bucket['name'];
            $gid = (string) $bucket['gid'];
            $groupEntries = $bucket['entries'];
            if ($gkind === 'internal') {
                $staff = count($groupEntries);
                $extras = [];
                foreach ($groupEntries as $entry) {
                    $eid = $this->entryId($entry);
                    $sawDesk = false;
                    foreach ($this->phones($entry, $numsByEntry) as $phone) {
                        if ($phone['desk_linked'] || isset($extNumbers[$phone['number']])) {
                            $sawDesk = true;
                            continue;
                        }
                        $extras[] = ['entry' => $entry, 'phone' => $phone, 'eid' => $eid];
                    }
                    if ($sawDesk) {
                        $out[] = $this->staffDuplicate($entry, $eid);
                    }
                }
                $out[] = $this->item(
                    'contact_list',
                    'list:internal-flat:' . md5($gid . '|' . $gname),
                    ['source_id' => 'internal-flat:' . $gid, 'name' => $gname, 'list_type' => 'shared', 'count' => $staff],
                    'skip',
                    [['severity' => 'info', 'code' => 'internal_group_skipped', 'field' => 'name', 'message_params' => ['n' => $staff]]],
                );
                foreach ($extras as $extra) {
                    $person = $this->guessPerson($extra['entry'], $personByUid);
                    $out[] = $this->item(
                        'contact',
                        'contact:extra:' . $extra['eid'] . ':' . $extra['phone']['number'],
                        [
                            'source_id' => 'extra:' . $extra['eid'],
                            'name' => $this->entryName($extra['entry']),
                            'primary_number' => $extra['phone']['number'],
                            'kind' => 'external',
                            'owner_ref' => $person,
                            'suggested_mobile' => true,
                        ],
                        'skip',
                        [['severity' => 'info', 'code' => 'extra_internal_number', 'field' => 'primary_number', 'suggestion' => ['person_ref' => $person]]],
                    );
                }
                continue;
            }
            $ownerUid = (string) $bucket['owner'];
            $ownerRef = $personByUid[$ownerUid] ?? null;
            $nameMatch = $gkind === 'private' && $ownerRef === null ? $this->ownerFromGroupName($gname, $people) : null;
            $issuesList = [];
            $guessedOwner = false;
            if ($nameMatch !== null) {
                // One person whose name matches the list name: use them as the owner (changeable on the step).
                $ownerRef = $nameMatch;
                $guessedOwner = true;
                $issuesList[] = ['severity' => 'info', 'code' => 'owner_from_list_name', 'field' => 'owner_ref', 'suggestion' => ['owner_ref' => $nameMatch]];
            }
            $memberKeys = [];
            $listKey = 'list:flat:' . md5($gid . '|' . mb_strtolower($gname) . '|' . $gkind);
            foreach ($groupEntries as $entry) {
                $eid = $this->stableEntryId($entry, $gname);
                $phones = $this->phones($entry, $numsByEntry);
                $usable = [];
                $notesBits = $this->noteBits($entry);
                $staffLinked = false;
                foreach ($phones as $phone) {
                    if ($phone['fax']) {
                        $notesBits[] = 'Fax: ' . $phone['number'];
                        continue;
                    }
                    if ($phone['desk_linked'] || isset($extNumbers[$phone['number']])) {
                        $staffLinked = true;
                        if ($gkind === 'private') {
                            $usable[] = $phone;
                        }
                        continue;
                    }
                    $usable[] = $phone;
                }
                if ($staffLinked && $gkind !== 'private') {
                    $out[] = $this->staffDuplicate($entry, $eid);
                    continue;
                }
                if ($usable === []) {
                    continue;
                }
                $mail = $this->firstEmail($entry, $mailsByEntry[$eid] ?? []);
                $issues = $issuesList;
                if (!empty($entry['image']) || !empty($entry['imageurl']) || !empty($entry['picture'])) {
                    $issues[] = ['severity' => 'info', 'code' => 'image_skipped', 'field' => 'image'];
                }
                if (!empty($entry['xmpp']) || !empty($entry['jabber'])) {
                    $issues[] = ['severity' => 'info', 'code' => 'xmpp_skipped', 'field' => 'xmpp'];
                }
                $mode = $extraMode;
                if ($mode === self::MODE_ROW && count($usable) > 2) {
                    $issues[] = ['severity' => 'info', 'code' => 'extra_numbers', 'field' => 'primary_number', 'suggestion' => ['choices' => [self::MODE_NOTES, self::MODE_SPLIT]]];
                    $mode = self::MODE_NOTES;
                }
                $slices = $this->slices($usable, $this->entryName($entry), $mode, $notesBits);
                foreach ($slices as $i => $slice) {
                    $nk = 'contact:' . $eid . ($i > 0 ? ':' . $i : '');
                    $scope = ($gkind === 'private' ? 'p:' . ($ownerRef ?? $ownerUid) : 'e:' . $gid)
                        . '|' . mb_strtolower($slice['name']) . '|' . $slice['primary_number'];
                    $status = 'new';
                    $merged = isset($seenScope[$scope]);
                    if ($merged) {
                        $issues[] = ['severity' => 'info', 'code' => 'merge', 'field' => 'name'];
                        $status = 'skip';
                    } else {
                        $seenScope[$scope] = $nk;
                    }
                    $payload = [
                        'source_id' => $eid . ($i > 0 ? ':' . $i : ''),
                        'name' => $slice['name'],
                        'primary_number' => $slice['primary_number'],
                        'secondary_number' => $slice['secondary_number'],
                        'email' => $mail,
                        'organization' => trim((string) ($entry['company'] ?? $entry['organization'] ?? '')),
                        'notes' => $slice['notes'],
                        'kind' => $gkind === 'private' ? 'private' : 'external',
                    ];
                    if ($gkind === 'private') {
                        $payload['owner_ref'] = $ownerRef;
                        if ($guessedOwner) {
                            $issues[] = ['severity' => 'info', 'code' => 'owner_from_list_name', 'field' => 'owner_ref', 'suggestion' => ['owner_ref' => $ownerRef]];
                        }
                    }
                    $teamKey = $teamByName[mb_strtolower($gname)] ?? '';
                    if ($gkind === 'external' && $teamKey !== '') {
                        $payload['team_ref'] = $teamKey;
                        $issues[] = ['severity' => 'info', 'code' => 'team_named_group', 'field' => 'team_ref', 'suggestion' => ['team_ref' => $teamKey]];
                    }
                    $ownerWaiting = $gkind === 'private' && $ownerRef === null && !$merged;
                    if ($ownerWaiting) {
                        $status = 'skip';
                        $payload['book_ref'] = $listKey;
                        foreach ($this->pickOwnerIssues($nameMatch) as $ownerIssue) {
                            $issues[] = $ownerIssue;
                        }
                    }
                    if ($gkind === 'private' && $staffLinked) {
                        $issues[] = ['severity' => 'info', 'code' => 'number_matches_desk', 'field' => 'primary_number'];
                    }
                    $out[] = $this->item('contact', $nk, $payload, $status, $issues);
                    if ($status !== 'skip' || $ownerWaiting) {
                        $memberKeys[] = $nk;
                    }
                }
            }
            if ($gkind === 'external') {
                $out[] = $this->item(
                    'contact_list',
                    $listKey,
                    [
                        'source_id' => 'flat-group:' . $gid . ':' . $gname,
                        'name' => $gname,
                        'list_type' => 'shared',
                        'visibility' => 'all',
                        'member_keys' => $memberKeys,
                        'member_kind' => 'contact',
                    ],
                    'new',
                    [],
                );
                $out[] = $this->item(
                    'list_acl',
                    'acl:' . $listKey . ':all:',
                    ['list_ref' => $listKey, 'subject_kind' => 'all'],
                    'new',
                    [],
                );
            }
            if ($gkind === 'private' && $ownerRef !== null && !$flattenPrivate) {
                $out[] = $this->item(
                    'contact_list',
                    $listKey,
                    [
                        'source_id' => 'flat-group:' . $gid . ':' . $gname,
                        'name' => $gname,
                        'list_type' => 'private',
                        'owner_ref' => $ownerRef,
                        'member_keys' => $memberKeys,
                        'member_kind' => 'contact',
                    ],
                    'new',
                    $issuesList,
                );
            } elseif ($gkind === 'private' && $ownerRef === null && !$flattenPrivate) {
                $out[] = $this->item(
                    'contact_list',
                    $listKey,
                    [
                        'source_id' => 'flat-group:' . $gid . ':' . $gname,
                        'name' => $gname,
                        'list_type' => 'private',
                        'owner_uid' => $ownerUid,
                        'member_keys' => $memberKeys,
                        'member_kind' => 'contact',
                    ],
                    'skip',
                    $this->pickOwnerIssues($nameMatch),
                );
            }
        }

        return $out;
    }

    private function flatKind(string $type): string
    {
        $t = strtolower(trim($type));
        if ($t === 'private' || $t === '2') {
            return 'private';
        }
        if ($t === 'external' || $t === '1') {
            return 'external';
        }

        return 'internal';
    }

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     */
    private function ownerFromGroupName(string $groupName, array $people): ?string
    {
        $groupTokens = $this->nameTokens($groupName);
        if ($groupTokens === []) {
            return null;
        }
        $hits = [];
        foreach ($people as $item) {
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $nk = (string) ($item['natural_key'] ?? '');
            if ($nk === '') {
                continue;
            }
            $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
            $user = trim((string) ($payload['username'] ?? ''));
            $display = trim((string) ($payload['display_name'] ?? ''));
            if ($this->phraseTokens($groupTokens, $user) || $this->phraseTokens($groupTokens, $display)) {
                $hits[$nk] = true;
            }
        }
        if (count($hits) !== 1) {
            return null;
        }

        return array_key_first($hits);
    }

    /**
     * @param list<string> $groupTokens
     */
    private function phraseTokens(array $groupTokens, string $value): bool
    {
        if (mb_strlen($value) < 3) {
            return false;
        }
        $needle = $this->nameTokens($value);
        $n = count($needle);
        $h = count($groupTokens);
        if ($n === 0 || $n > $h) {
            return false;
        }
        for ($i = 0; $i <= $h - $n; $i++) {
            if (array_slice($groupTokens, $i, $n) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function nameTokens(string $value): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($value));
        if ($parts === false) {
            return [];
        }
        $out = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pickOwnerIssues(?string $nameMatch): array
    {
        $issues = [[
            'severity' => 'warning',
            'code' => 'owner_not_imported',
            'field' => 'owner_ref',
            'suggestion' => ['choices' => ['reassign', 'skip']],
        ]];
        if ($nameMatch !== null) {
            $issues[] = [
                'severity' => 'warning',
                'code' => 'owner_name_match',
                'field' => 'owner_ref',
                'suggestion' => ['owner_ref' => $nameMatch],
            ];
        }

        return $issues;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function staffDuplicate(array $entry, string $eid): array
    {
        return $this->item(
            'contact',
            'contact:staff:' . $eid,
            [
                'source_id' => $eid,
                'name' => $this->entryName($entry),
                'kind' => 'external',
            ],
            'skip',
            [['severity' => 'info', 'code' => 'staff_duplicate', 'field' => 'primary_number']],
        );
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

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $desks
     * @return array<string, true>
     */
    private function deskNumbers(array $desks): array
    {
        $out = [];
        foreach ($desks as $item) {
            if (($item['kind'] ?? '') !== 'extension') {
                continue;
            }
            $n = trim((string) ($item['payload']['number'] ?? ''));
            if ($n !== '') {
                $out[$n] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $people
     * @return array<string, string>
     */
    private function peopleBySource(array $people): array
    {
        $out = [];
        foreach ($people as $item) {
            if (($item['kind'] ?? '') !== 'person') {
                continue;
            }
            $uid = (string) ($item['payload']['source_id'] ?? '');
            if ($uid === '') {
                $uid = preg_replace('/^login:/', '', (string) $item['natural_key']) ?? '';
            }
            $sid = (string) ($item['payload']['source_uid'] ?? $item['payload']['uid'] ?? '');
            if ($sid !== '') {
                $out[$sid] = (string) $item['natural_key'];
            }
            if ($uid !== '') {
                $out[$uid] = (string) $item['natural_key'];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $numbers
     * @return array<string, list<array<string, mixed>>>
     */
    private function indexByEntry(array $numbers, array $entries): array
    {
        $out = [];
        foreach ($numbers as $row) {
            $eid = (string) ($row['entryid'] ?? $row['entry_id'] ?? '');
            if ($eid !== '') {
                $out[$eid][] = $row;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, list<array<string, mixed>>> $numsByEntry
     * @return list<array{number: string, type: string, rank: int, fax: bool, e164: string, desk_linked: bool}>
     */
    private function phones(array $entry, array $numsByEntry): array
    {
        $eid = $this->entryId($entry);
        $rows = $numsByEntry[$eid] ?? [];
        if ($rows === []) {
            for ($i = 1; $i <= 17; $i++) {
                $num = trim((string) ($entry['phone_' . $i . '_number'] ?? $entry['phone' . $i . '_number'] ?? ''));
                if ($num === '') {
                    continue;
                }
                $type = strtolower(trim((string) ($entry['phone_' . $i . '_type'] ?? $entry['phone' . $i . '_type'] ?? 'other')));
                $linked = trim((string) ($entry['phone_' . $i . '_extension'] ?? ''));
                $rows[] = [
                    'number' => $num,
                    'type' => $type,
                    'E164' => $entry['phone_' . $i . '_E164'] ?? '',
                    'extension' => $linked,
                ];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $num = trim((string) ($row['number'] ?? $row['data'] ?? ''));
            $e164 = trim((string) ($row['E164'] ?? $row['e164'] ?? ''));
            if ($e164 !== '') {
                $num = $e164;
            }
            if ($num === '') {
                continue;
            }
            $type = strtolower(trim((string) ($row['type'] ?? $row['number_type'] ?? 'other')));
            $fax = str_contains($type, 'fax');
            $linked = trim((string) ($row['extension'] ?? $row['phone_extension'] ?? ''));
            $deskLinked = $linked !== '' && $linked !== '0';
            $out[] = [
                'number' => $num,
                'type' => $type,
                'rank' => $this->rank($type),
                'fax' => $fax,
                'e164' => $e164,
                'desk_linked' => $deskLinked,
            ];
        }
        usort($out, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return $out;
    }

    private function rank(string $type): int
    {
        if (str_contains($type, 'work') || str_contains($type, 'office') || str_contains($type, 'business')) {
            return 0;
        }
        if (str_contains($type, 'cell') || str_contains($type, 'mobile')) {
            return 1;
        }
        if (str_contains($type, 'home')) {
            return 2;
        }

        return 3;
    }

    /**
     * @param array<string, mixed> $entry
     */
    /**
     * @param array<string, mixed> $entry
     */
    private function stableEntryId(array $entry, string $group): string
    {
        $eid = $this->entryId($entry);
        if ($eid !== '') {
            return $eid;
        }
        $phone = (string) ($entry['phone_1_number'] ?? $entry['number'] ?? '');

        return 'row-' . substr(sha1($group . '|' . $this->entryName($entry) . '|' . $phone), 0, 12);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function entryId(array $entry): string
    {
        return (string) ($entry['id'] ?? $entry['entryid'] ?? $entry['uid'] ?? '');
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function entryName(array $entry): string
    {
        $display = trim((string) ($entry['displayname'] ?? $entry['display_name'] ?? ''));
        if ($display !== '') {
            return $display;
        }
        $fl = trim(trim((string) ($entry['fname'] ?? $entry['firstname'] ?? '')) . ' ' . trim((string) ($entry['lname'] ?? $entry['lastname'] ?? '')));
        if ($fl !== '') {
            return $fl;
        }

        return trim((string) ($entry['company'] ?? $entry['organization'] ?? 'Contact'));
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function noteBits(array $entry): array
    {
        $bits = [];
        foreach (['title', 'jobtitle'] as $k) {
            $v = trim((string) ($entry[$k] ?? ''));
            if ($v !== '') {
                $bits[] = $v;
            }
        }
        $addr = trim(implode(' ', array_filter([
            (string) ($entry['address'] ?? ''),
            (string) ($entry['city'] ?? ''),
            (string) ($entry['state'] ?? ''),
            (string) ($entry['zip'] ?? ''),
        ], static fn (string $s): bool => trim($s) !== '')));
        if ($addr !== '') {
            $bits[] = $addr;
        }
        foreach (['website', 'url', 'website1', 'website2'] as $k) {
            $v = trim((string) ($entry[$k] ?? ''));
            if ($v !== '') {
                $bits[] = $v;
            }
        }

        return $bits;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<array<string, mixed>> $mails
     */
    private function firstEmail(array $entry, array $mails): string
    {
        foreach ($mails as $row) {
            $e = strtolower(trim((string) ($row['email'] ?? $row['address'] ?? '')));
            if ($e !== '') {
                return $e;
            }
        }
        for ($i = 1; $i <= 5; $i++) {
            $e = strtolower(trim((string) ($entry['email_' . $i . '_address'] ?? $entry['email' . $i] ?? '')));
            if ($e !== '') {
                return $e;
            }
        }

        return strtolower(trim((string) ($entry['email'] ?? '')));
    }

    /**
     * @param list<array{number: string, type: string, rank: int, fax: bool, e164: string}> $usable
     * @param list<string> $notesBits
     * @return list<array{name: string, primary_number: string, secondary_number: string, notes: string}>
     */
    private function slices(array $usable, string $name, string $mode, array $notesBits): array
    {
        if ($mode === self::MODE_SPLIT) {
            $out = [];
            foreach ($usable as $i => $phone) {
                $label = $name;
                if ($i > 0) {
                    $t = $phone['type'] !== '' ? ucfirst($phone['type']) : 'Line';
                    $label = $name . ' (' . $t . ')';
                }
                $out[] = [
                    'name' => $label,
                    'primary_number' => $phone['number'],
                    'secondary_number' => '',
                    'notes' => implode('; ', $notesBits),
                ];
            }

            return $out;
        }
        $rest = [];
        foreach (array_slice($usable, 2) as $phone) {
            $rest[] = ucfirst($phone['type']) . ': ' . $phone['number'];
        }
        $notes = array_merge($notesBits, $rest);

        return [[
            'name' => $name,
            'primary_number' => $usable[0]['number'],
            'secondary_number' => $usable[1]['number'] ?? '',
            'notes' => implode('; ', $notes),
        ]];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, string> $personByUid
     */
    private function guessPerson(array $entry, array $personByUid): string
    {
        $uid = (string) ($entry['user'] ?? $entry['uid'] ?? $entry['userid'] ?? '');

        return $personByUid[$uid] ?? '';
    }

    /**
     * @param array<string, array<string, mixed>> $userSettings
     * @param array<string, array<string, mixed>> $groupSettings
     * @param array<string, string> $personByUid
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $teams
     * @return array<string, array{kind: string, subjects: list<array{kind: string, ref: string}>}>
     */
    private function visibility(array $userSettings, array $groupSettings, array $personByUid, array $teams): array
    {
        $teamByGid = [];
        foreach ($teams as $team) {
            if (($team['kind'] ?? '') !== 'team') {
                continue;
            }
            $sid = (string) ($team['payload']['source_id'] ?? $team['payload']['gid'] ?? '');
            if ($sid !== '') {
                $teamByGid[$sid] = (string) $team['natural_key'];
            }
        }
        $out = [];
        $collect = function (string $gid, string $kind, string $ref) use (&$out): void {
            $out[$gid]['kind'] = 'restricted';
            $out[$gid]['subjects'][] = ['kind' => $kind, 'ref' => $ref];
        };
        foreach ($groupSettings as $gid => $kv) {
            foreach ($kv as $key => $val) {
                if (!str_contains(strtolower((string) $key), 'contact')) {
                    continue;
                }
                foreach ($this->idList($val) as $cmGid) {
                    $ref = $teamByGid[(string) $gid] ?? '';
                    if ($ref !== '') {
                        $collect($cmGid, 'group', $ref);
                    }
                }
            }
        }
        foreach ($userSettings as $uid => $kv) {
            foreach ($kv as $key => $val) {
                if (!str_contains(strtolower((string) $key), 'contact')) {
                    continue;
                }
                $pref = $personByUid[(string) $uid] ?? '';
                if ($pref === '') {
                    continue;
                }
                foreach ($this->idList($val) as $cmGid) {
                    $collect($cmGid, 'user', $pref);
                }
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function idList(mixed $val): array
    {
        if (is_array($val)) {
            $arr = $val;
        } else {
            $decoded = json_decode((string) $val, true);
            $arr = is_array($decoded) ? $decoded : (preg_split('/\s*,\s*/', trim((string) $val)) ?: []);
        }
        $out = [];
        foreach ($arr as $id) {
            if (is_array($id)) {
                $id = $id['id'] ?? $id['gid'] ?? '';
            }
            $id = trim((string) $id);
            if ($id !== '') {
                $out[] = $id;
            }
        }

        return $out;
    }
}
