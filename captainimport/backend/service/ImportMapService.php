<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\Modules\CaptainImport\Map\ContactsMapper;
use CaptainPbx\Modules\CaptainImport\Map\DesksMapper;
use CaptainPbx\Modules\CaptainImport\Map\FavoritesMapper;
use CaptainPbx\Modules\CaptainImport\Map\HandlingMapper;
use CaptainPbx\Modules\CaptainImport\Map\HistoryMapper;
use CaptainPbx\Modules\CaptainImport\Map\IdentityLinks;
use CaptainPbx\Modules\CaptainImport\Map\InboundMapper;
use CaptainPbx\Modules\CaptainImport\Map\OutboundMapper;
use CaptainPbx\Modules\CaptainImport\Map\PeopleMapper;
use CaptainPbx\Modules\CaptainImport\Map\SoundsMapper;
use CaptainPbx\Modules\CaptainImport\Map\TeamsMapper;
use CaptainPbx\Modules\CaptainImport\Map\TrunksMapper;
use CaptainPbx\Modules\CaptainImport\Source\StagingDatabase;

final class ImportMapService
{
    use ClaimsStep;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly ImportPaths $paths,
        private readonly StagingDatabase $staging,
        private readonly TeamsMapper $teams,
        private readonly PeopleMapper $people,
        private readonly DesksMapper $desks,
        private readonly ContactsMapper $contacts,
        private readonly FavoritesMapper $favorites,
        private readonly SoundsMapper $sounds,
        private readonly TrunksMapper $trunks,
        private readonly OutboundMapper $outbound,
        private readonly HandlingMapper $handling,
        private readonly InboundMapper $inbound,
        private readonly HistoryMapper $history,
        private readonly ReservedDialNumbers $reserved,
        private readonly IdentityLinks $links,
        private readonly ImportItemSecrets $secrets,
    ) {
    }

    /**
     * @return array{step: string, count: int}
     */
    public function mapStep(string $jobId, string $stepKey): array
    {
        return $this->map($this->current->requireTenant(), $jobId, $stepKey);
    }

    /**
     * @return array{step: string, count: int}
     */
    public function map(TenantContext $hint, string $jobId, string $stepKey): array
    {
        $job = $this->factory->tenant('captainimport_jobs', $hint)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $hint->tenantId()));
        $job = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        if ((string) $job['status'] === 'cancelled') {
            throw new ConflictException('This import cannot be mapped');
        }
        if (!in_array($stepKey, ['teams', 'people', 'desks', 'contacts', 'favorites', 'sounds', 'trunks', 'outbound', 'handling', 'inbound', 'voicemail_messages', 'history'], true)) {
            throw new ValidationException(['step' => ['unsupported']]);
        }
        if (!$this->stageDone($ctx, $jobId)) {
            throw new ConflictException('Stage the backup before mapping');
        }
        $items = $this->itemsFor($jobId, $job, $stepKey);
        $table = $this->factory->tenant('captainimport_items', $ctx);
        foreach ($table->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $row) {
            $table->delete((string) $row['id']);
        }
        $n = 0;
        foreach ($items as $item) {
            $table->insert([
                'job_id' => $jobId,
                'step_key' => $stepKey,
                'kind' => $item['kind'],
                'source_key' => trim((string) ($item['payload']['source_id'] ?? '')) !== ''
                    ? (string) $item['payload']['source_id']
                    : (string) $item['natural_key'],
                'natural_key' => $item['natural_key'],
                'payload_enc' => $this->secrets->encrypt($item['payload']),
                'existing_id' => null,
                'status' => $item['status'],
                'issues_json' => json_encode($item['issues'], JSON_THROW_ON_ERROR),
                'order_key' => str_pad((string) $n, 8, '0', STR_PAD_LEFT),
                'payload_hash' => hash('sha256', (string) json_encode($item['payload'])),
            ]);
            $n++;
        }
        $staffRows = 0;
        if ($stepKey === 'contacts') {
            foreach ($items as $item) {
                foreach ($item['issues'] as $issue) {
                    if (($issue['code'] ?? '') === 'internal_group_skipped') {
                        $staffRows += (int) ($issue['message_params']['n'] ?? 0);
                    }
                }
            }
        }
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $counts = ['items' => $n];
            if ($stepKey === 'contacts') {
                $counts['staff_rows'] = $staffRows;
            }
            $steps->update((string) $step['id'], [
                'status' => 'review',
                'counts_json' => json_encode($counts, JSON_THROW_ON_ERROR),
            ]);
        }
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'current_step' => $stepKey,
        ]);

        $out = ['step' => $stepKey, 'count' => $n];
        if ($stepKey === 'contacts') {
            $out['staff_rows'] = $staffRows;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $job
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function historyItems(string $jobId, array $job, \PDO $pdo, string $stepKey): array
    {
        $settings = is_string($job['settings_json'] ?? null) ? json_decode((string) $job['settings_json'], true) : [];
        $settings = is_array($settings) ? $settings : [];
        $boxes = [];
        foreach (array_merge($this->staging->all($pdo, 'users'), $this->staging->all($pdo, 'core_users')) as $row) {
            $number = trim((string) ($row['extension'] ?? ''));
            if ($number !== '') {
                $boxes[$number] = $number;
            }
        }
        $trunks = [];
        foreach ($this->staging->all($pdo, 'core_trunks') as $row) {
            $name = trim((string) ($row['name'] ?? $row['channelid'] ?? ''));
            if ($name === '') {
                continue;
            }
            $trunks[] = [
                'name' => $name,
                'id' => trim((string) ($row['trunkid'] ?? $row['id'] ?? '')),
            ];
        }
        $patterns = [];
        foreach ($this->staging->all($pdo, 'outbound_route_patterns') as $row) {
            $pattern = trim((string) ($row['match_pattern_prefix'] ?? '')) . trim((string) ($row['match_pattern_pass'] ?? ''));
            if ($pattern !== '') {
                $patterns[] = $pattern;
            }
        }

        return $this->history->map($this->paths->jobDir($jobId) . '/history', $stepKey, [
            'timezone' => trim((string) ($settings['timezone'] ?? 'UTC')),
            'from' => trim((string) ($settings['history_from'] ?? '')),
            'to' => trim((string) ($settings['history_to'] ?? '')),
            'mailboxes' => array_values($boxes),
            'desks' => array_values($boxes),
            'trunks' => $trunks,
            'patterns' => $patterns,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function mediaIndex(string $jobId): array
    {
        $path = $this->paths->jobDir($jobId) . '/media-index.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    private function stageDone(TenantContext $ctx, string $jobId): bool
    {
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => 'stage']) as $step) {
            return (string) $step['status'] === 'done';
        }

        return false;
    }

    /**
     * @param array<string, mixed> $job
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function itemsFor(string $jobId, array $job, string $stepKey): array
    {
        $file = $this->paths->stagingFile($jobId);
        if (!is_file($file)) {
            throw new ConflictException('Stage the backup before mapping');
        }
        $pdo = $this->staging->open($file);
        if ($stepKey === 'sounds') {
            return $this->sounds->map(
                $this->staging->all($pdo, 'recordings'),
                $this->staging->all($pdo, 'announcement'),
                $this->staging->all($pdo, 'music'),
                $this->mediaIndex($jobId),
            );
        }
        if ($stepKey === 'trunks') {
            return $this->trunks->map(
                $this->staging->all($pdo, 'core_trunks'),
                $this->staging->all($pdo, 'pjsip'),
                $this->staging->all($pdo, 'trunk_dialpatterns'),
            );
        }
        if ($stepKey === 'outbound') {
            return $this->outbound->map(
                $this->staging->all($pdo, 'outbound_routes'),
                $this->staging->all($pdo, 'pinsets'),
                $this->staging->all($pdo, 'pinset_usage'),
            );
        }
        if ($stepKey === 'handling') {
            return $this->handling->map([
                'timegroups_groups' => $this->staging->all($pdo, 'timegroups_groups'),
                'timegroups_details' => $this->staging->all($pdo, 'timegroups_details'),
                'timeconditions' => $this->staging->all($pdo, 'timeconditions'),
                'daynight' => $this->staging->all($pdo, 'daynight'),
                'ringgroups' => $this->staging->all($pdo, 'ringgroups'),
                'queues_config' => $this->staging->all($pdo, 'queues_config'),
                'queues_details' => $this->staging->all($pdo, 'queues_details'),
                'astdb' => $this->staging->all($pdo, 'astdb'),
                'ivr_details' => $this->staging->all($pdo, 'ivr_details'),
                'ivr_entries' => $this->staging->all($pdo, 'ivr_entries'),
                'meetme' => $this->staging->all($pdo, 'meetme'),
                'paging_config' => $this->staging->all($pdo, 'paging_config'),
                'paging_groups' => $this->staging->all($pdo, 'paging_groups'),
                'parkplus' => $this->staging->all($pdo, 'parkplus'),
                'featurecodes' => $this->staging->all($pdo, 'featurecodes'),
                'outbound_routes' => $this->staging->all($pdo, 'outbound_routes'),
                'languages' => $this->staging->all($pdo, 'languages'),
                'setcid' => $this->staging->all($pdo, 'setcid'),
                'miscdests' => $this->staging->all($pdo, 'miscdests'),
            ], $this->takenNumbers(TenantContext::forTenant((string) ($job['tenant_id'] ?? '')), $pdo));
        }
        if ($stepKey === 'voicemail_messages' || $stepKey === 'history') {
            return $this->historyItems($jobId, $job, $pdo, $stepKey);
        }
        if ($stepKey === 'inbound') {
            return $this->inbound->map(
                $this->staging->all($pdo, 'core_incoming'),
                $this->staging->all($pdo, 'blacklist'),
                $this->staging->all($pdo, 'cidlookup'),
                [
                    'languages' => $this->staging->all($pdo, 'languages'),
                    'setcid' => $this->staging->all($pdo, 'setcid'),
                    'miscdests' => $this->staging->all($pdo, 'miscdests'),
                ],
            );
        }
        $settingsJson = is_string($job['settings_json'] ?? null) ? json_decode((string) $job['settings_json'], true) : [];
        $secretPolicy = is_array($settingsJson) ? (string) ($settingsJson['sip_secret'] ?? 'keep') : 'keep';
        if ($secretPolicy !== 'regenerate') {
            $secretPolicy = 'keep';
        }
        $groupSettings = [];
        foreach ($this->staging->all($pdo, 'userman_groups_settings') as $row) {
            $gid = (string) ($row['gid'] ?? $row['group_id'] ?? '');
            $key = (string) ($row['key'] ?? $row['keyword'] ?? '');
            if ($gid !== '' && $key !== '') {
                $groupSettings[$gid][$key] = $row['val'] ?? $row['value'] ?? '';
            }
        }
        $userSettings = [];
        foreach ($this->staging->all($pdo, 'userman_users_settings') as $row) {
            $uid = (string) ($row['uid'] ?? $row['user_id'] ?? '');
            $key = (string) ($row['key'] ?? $row['keyword'] ?? '');
            if ($uid !== '' && $key !== '') {
                $userSettings[$uid][$key] = $row['val'] ?? $row['value'] ?? '';
            }
        }
        $groups = $this->staging->all($pdo, 'userman_groups');
        $teams = $this->teams->map($groups, $groupSettings);
        $memberships = $this->memberships($groups, $this->staging->all($pdo, 'userman_users_groups'));
        $people = $this->people->map(
            $this->staging->all($pdo, 'userman_users'),
            $userSettings,
            $this->staging->all($pdo, 'userman_directories'),
            $memberships,
            $groupSettings,
        );
        $present = [];
        foreach ($this->staging->all($pdo, 'staged_modules') as $row) {
            $mod = strtolower((string) ($row['module'] ?? ''));
            if ($mod !== '') {
                $present[$mod] = true;
            }
        }
        $desks = $this->desks->map(
            $this->deskUsers($pdo),
            $this->staging->all($pdo, 'devices'),
            $this->staging->all($pdo, 'sip'),
            $this->staging->all($pdo, 'voicemail_mailboxes'),
            $this->staging->all($pdo, 'astdb'),
            $this->staging->all($pdo, 'findmefollow'),
            $secretPolicy,
            $this->staging->all($pdo, 'callforward_data'),
            $this->staging->all($pdo, 'dnd_astdb'),
            isset($present['callforward']),
            isset($present['donotdisturb']),
        );
        $linked = $this->links->links($people, $desks, $teams, $memberships);
        if ($stepKey === 'teams') {
            return $teams;
        }
        if ($stepKey === 'people') {
            $extra = [];
            foreach ($linked as $item) {
                if (($item['kind'] ?? '') === 'team_member') {
                    $extra[] = $item;
                }
            }

            return array_merge($people, $extra);
        }
        $deskExtra = [];
        foreach ($linked as $item) {
            $kind = (string) ($item['kind'] ?? '');
            if ($kind === 'person_extension_link' || ($kind === 'person' && !empty($item['payload']['suggested_from_desk']))) {
                $deskExtra[] = $item;
            }
        }
        $seated = $this->seatDesks($desks, $linked);
        if ($stepKey === 'desks') {
            return array_merge($seated, $deskExtra);
        }
        $settings = is_array($settingsJson) ? $settingsJson : [];
        $extraMode = (string) ($settings['contacts_extra_numbers'] ?? ContactsMapper::MODE_NOTES);
        if (!in_array($extraMode, [ContactsMapper::MODE_NOTES, ContactsMapper::MODE_SPLIT, ContactsMapper::MODE_ROW], true)) {
            $extraMode = ContactsMapper::MODE_NOTES;
        }
        $flat = $this->staging->all($pdo, 'contactmanager_flat');
        $tableEntries = $this->staging->all($pdo, 'contactmanager_group_entries');
        $contactItems = $this->contacts->map(
            $this->staging->all($pdo, 'contactmanager_groups'),
            $tableEntries,
            $this->staging->all($pdo, 'contactmanager_entry_numbers'),
            $this->staging->all($pdo, 'contactmanager_entry_emails'),
            $userSettings,
            $groupSettings,
            $people,
            $teams,
            $seated,
            $extraMode,
            !empty($settings['flatten_private_lists']),
            $flat,
        );
        if ($stepKey === 'contacts') {
            return $contactItems;
        }

        return $this->favorites->map(
            $this->staging->all($pdo, 'favorite'),
            $this->staging->all($pdo, 'contactmanager_entry_speeddials'),
            array_merge($tableEntries, $flat),
            array_merge($people, $deskExtra),
            $seated,
            $contactItems,
            $teams,
        );
    }

    /**
     * @return array<string, string>
     */
    private function takenNumbers(TenantContext $ctx, \PDO $pdo): array
    {
        $taken = [];
        foreach ($this->deskUsers($pdo) as $user) {
            $number = trim((string) ($user['extension'] ?? ''));
            if ($number !== '') {
                $taken[$number] = 'desk';
            }
        }
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            $number = trim((string) ($row['number'] ?? ''));
            if ($number !== '') {
                $taken[$number] = 'desk';
            }
        }
        foreach (array_keys($taken) as $number) {
            $number = (string) $number;
            $owner = $this->reserved->ownerOf($ctx, $number);
            if ($owner !== null && $owner !== '') {
                $taken[$number] = $owner;
            }
        }

        return $taken;
    }

    /**
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $desks
     * @param list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}> $linked
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function seatDesks(array $desks, array $linked): array
    {
        $owner = [];
        $firstTeam = [];
        foreach ($linked as $item) {
            if (($item['kind'] ?? '') === 'person_extension_link') {
                $owner[(string) ($item['payload']['extension_ref'] ?? '')] = (string) ($item['payload']['person_ref'] ?? '');
            }
            if (($item['kind'] ?? '') === 'team_member') {
                $pref = (string) ($item['payload']['person_ref'] ?? '');
                if ($pref !== '' && !isset($firstTeam[$pref])) {
                    $firstTeam[$pref] = (string) ($item['payload']['team_ref'] ?? '');
                }
            }
        }
        foreach ($desks as $i => $item) {
            if (($item['kind'] ?? '') !== 'extension') {
                continue;
            }
            $pref = $owner[(string) ($item['natural_key'] ?? '')] ?? '';
            $team = $pref !== '' ? ($firstTeam[$pref] ?? '') : '';
            if ($team !== '') {
                $desks[$i]['payload']['team_ref'] = $team;
            }
        }

        return $desks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deskUsers(\PDO $pdo): array
    {
        $core = $this->staging->all($pdo, 'core_users');
        if ($core !== []) {
            return $core;
        }

        return $this->staging->all($pdo, 'users');
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @param list<array<string, mixed>> $tableRows
     * @return list<array{uid: string, gid: string}>
     */
    private function memberships(array $groups, array $tableRows): array
    {
        $out = [];
        $seen = [];
        $add = static function (string $uid, string $gid) use (&$out, &$seen): void {
            if ($uid === '' || $gid === '') {
                return;
            }
            $k = $uid . ':' . $gid;
            if (isset($seen[$k])) {
                return;
            }
            $seen[$k] = true;
            $out[] = ['uid' => $uid, 'gid' => $gid];
        };
        foreach ($tableRows as $row) {
            $add((string) ($row['uid'] ?? $row['user_id'] ?? ''), (string) ($row['gid'] ?? $row['group_id'] ?? ''));
        }
        foreach ($groups as $group) {
            $gid = (string) ($group['id'] ?? '');
            $users = $group['users'] ?? [];
            if (is_string($users)) {
                $decoded = json_decode($users, true);
                $users = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($users)) {
                continue;
            }
            foreach ($users as $uid) {
                if (is_array($uid)) {
                    $uid = $uid['id'] ?? $uid['uid'] ?? '';
                }
                $add((string) $uid, $gid);
            }
        }

        return $out;
    }
}
