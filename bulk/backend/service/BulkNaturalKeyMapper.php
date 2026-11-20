<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Service;

use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use RuntimeException;

/**
 * Strips Captain ULIDs from Bulk CSV and links rows by operator-facing names/numbers.
 */
final class BulkNaturalKeyMapper
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly DestinationRegistry $destinations,
    ) {
    }

    /**
     * Rewrite a tables.json payload so sheet field keys hold natural-key values (no Record IDs).
     *
     * @param array<string, mixed> $tablesPayload
     * @return array<string, mixed>
     */
    public function toFriendly(string $packId, string $tenantId, array $tablesPayload, BulkSheet $sheet): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $src = is_array($tablesPayload['tenants'][$tenantId] ?? null)
            ? $tablesPayload['tenants'][$tenantId]
            : [];
        if ($src === [] && is_array($tablesPayload['tenants'] ?? null)) {
            foreach ($tablesPayload['tenants'] as $tables) {
                if (is_array($tables)) {
                    $src = $tables;
                    break;
                }
            }
        }

        $out = [];
        foreach ($sheet->recordTypes as $type) {
            $list = is_array($src[$type->table] ?? null) ? $src[$type->table] : [];
            $friendly = [];
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $friendly[] = $this->friendlyRow($packId, $type->id, $row, $src, $ctx);
            }
            $out[$type->table] = $friendly;
        }

        return [
            'tenant_tables' => $sheet->tables(),
            'global_tables' => [],
            'global' => [],
            'tenants' => [$tenantId => $out],
        ];
    }

    /**
     * Resolve preview rows back to DB columns + ids for DataPack import.
     *
     * @param list<array{record_type?: string, table?: string, values?: array<string, mixed>}> $rows
     * @return list<array{record_type: string, table: string, values: array<string, mixed>}>
     */
    public function toDatabase(string $packId, string $tenantId, array $rows, BulkSheet $sheet): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $ordered = $this->orderTypes($packId);
        $byType = [];
        foreach ($rows as $row) {
            $type = (string) ($row['record_type'] ?? '');
            $byType[$type][] = $row;
        }
        $out = [];
        $idMaps = []; // table => naturalKey => id
        foreach ($ordered as $typeId) {
            foreach ($byType[$typeId] ?? [] as $entry) {
                $type = $sheet->recordTypeById($typeId);
                if ($type === null) {
                    continue;
                }
                $values = is_array($entry['values'] ?? null) ? $entry['values'] : [];
                $db = $this->databaseRow($packId, $typeId, $values, $ctx, $idMaps);
                $out[] = [
                    'record_type' => $type->id,
                    'table' => $type->table,
                    'values' => $db,
                ];
            }
        }
        // Any leftover types not in ordered list
        foreach ($byType as $typeId => $list) {
            if (in_array($typeId, $ordered, true)) {
                continue;
            }
            foreach ($list as $entry) {
                $type = $sheet->recordTypeById($typeId);
                if ($type === null) {
                    continue;
                }
                $values = is_array($entry['values'] ?? null) ? $entry['values'] : [];
                $db = $this->databaseRow($packId, $typeId, $values, $ctx, $idMaps);
                $out[] = [
                    'record_type' => $type->id,
                    'table' => $type->table,
                    'values' => $db,
                ];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function orderTypes(string $packId): array
    {
        return match ($packId) {
            'outbound' => ['route', 'pattern', 'route_trunk'],
            'ringgroups' => ['group', 'member'],
            'queues' => ['queue', 'pause_reason', 'member'],
            'paging' => ['group', 'member'],
            'parking' => ['lot', 'space'],
            'ivr' => ['flow', 'node', 'edge'],
            'directory' => ['contact', 'list', 'list_member', 'favorite'],
            'businesshours' => ['schedule', 'interval', 'profile'],
            'conferences' => ['room', 'directory', 'acl'],
            'callingpolicy' => ['pin_list', 'account_list', 'pin', 'account_code', 'policy'],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $src
     * @return array<string, mixed>
     */
    private function friendlyRow(string $packId, string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        return match ($packId) {
            'outbound' => $this->friendlyOutbound($typeId, $row, $src, $ctx),
            'ringgroups' => $this->friendlyRinggroups($typeId, $row, $src, $ctx),
            'queues' => $this->friendlyQueues($typeId, $row, $src, $ctx),
            'paging' => $this->friendlyPaging($typeId, $row, $src, $ctx),
            'parking' => $this->friendlyParking($typeId, $row, $src),
            'inbound' => $this->friendlyInbound($row, $ctx),
            'trunks' => $this->pick($row, ['name', 'host', 'port', 'transport', 'context', 'enabled', 'username']),
            'ivr' => $this->friendlyIvr($typeId, $row, $src),
            'directory' => $this->friendlyDirectory($typeId, $row, $src, $ctx),
            'businesshours' => $this->friendlyBusinesshours($typeId, $row, $src),
            'featurecodes' => [
                'feature_key' => (string) ($row['feature_id'] ?? ''),
                'digits' => (string) ($row['pattern'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ],
            'conferences' => $this->friendlyConferences($typeId, $row, $src),
            'callingpolicy' => $this->friendlyCallingpolicy($typeId, $row, $src),
            'cdr' => $this->pick($row, ['linkedid', 'src', 'dst', 'disposition', 'billsec', 'start_at', 'day', 'answered']),
            'cel' => [
                'eventtype' => (string) ($row['type'] ?? $row['eventtype'] ?? ''),
                'cid_num' => (string) ($row['cid_num'] ?? ''),
                'exten' => (string) ($row['exten'] ?? ''),
                'linkedid' => (string) ($row['linkedid'] ?? ''),
                'created_at' => (string) ($row['occurred_at'] ?? $row['created_at'] ?? ''),
            ],
            default => $this->stripId($row),
        };
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, array<string, string>> $idMaps
     * @return array<string, mixed>
     */
    private function databaseRow(string $packId, string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        return match ($packId) {
            'outbound' => $this->dbOutbound($typeId, $values, $ctx, $idMaps),
            'ringgroups' => $this->dbRinggroups($typeId, $values, $ctx, $idMaps),
            'queues' => $this->dbQueues($typeId, $values, $ctx, $idMaps),
            'paging' => $this->dbPaging($typeId, $values, $ctx, $idMaps),
            'parking' => $this->dbParking($typeId, $values, $ctx, $idMaps),
            'inbound' => $this->dbInbound($values, $ctx, $idMaps),
            'trunks' => $this->dbTrunks($values, $ctx, $idMaps),
            'ivr' => $this->dbIvr($typeId, $values, $ctx, $idMaps),
            'directory' => $this->dbDirectory($typeId, $values, $ctx, $idMaps),
            'businesshours' => $this->dbBusinesshours($typeId, $values, $ctx, $idMaps),
            'featurecodes' => $this->dbFeaturecodes($values, $ctx, $idMaps),
            'conferences' => $this->dbConferences($typeId, $values, $ctx, $idMaps),
            'callingpolicy' => $this->dbCallingpolicy($typeId, $values, $ctx, $idMaps),
            'cdr', 'cel' => throw new RuntimeException('CDR/CEL import is export-oriented; use Captain Vault for restore'),
            default => $this->withId($values, Ulid::generate()),
        };
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function stripId(array $row): array
    {
        unset($row['id'], $row['tenant_id']);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function pick(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $row)) {
                $out[$k] = $row[$k];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private function withId(array $values, string $id): array
    {
        return ['id' => $id] + $values;
    }

    private function findIdByName(string $table, TenantContext $ctx, string $name, string $column = 'name'): ?string
    {
        if ($name === '') {
            return null;
        }
        foreach ($this->factory->tenant($table, $ctx)->all() as $row) {
            if (strcasecmp((string) ($row[$column] ?? ''), $name) === 0) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    private function extensionIdByNumber(TenantContext $ctx, string $number): ?string
    {
        if ($number === '') {
            return null;
        }
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            if ((string) ($row['number'] ?? '') === $number) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    private function extensionNumberById(TenantContext $ctx, string $id): string
    {
        if ($id === '') {
            return '';
        }
        $row = $this->factory->tenant('extensions_extensions', $ctx)->find($id);

        return $row ? (string) ($row['number'] ?? '') : '';
    }

    private function nameById(string $table, array $src, string $id, string $column = 'name'): string
    {
        foreach (is_array($src[$table] ?? null) ? $src[$table] : [] as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row[$column] ?? '');
            }
        }

        return '';
    }

    // --- outbound ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyOutbound(string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        return match ($typeId) {
            'route' => [
                'name' => (string) ($row['name'] ?? ''),
                'priority' => (string) ($row['priority'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ],
            'pattern' => [
                'route_name' => $this->nameById('outbound_routes', $src, (string) ($row['route_id'] ?? '')),
                'pattern' => (string) ($row['match_pattern'] ?? $row['pattern'] ?? ''),
            ],
            'route_trunk' => [
                'route_name' => $this->nameById('outbound_routes', $src, (string) ($row['route_id'] ?? '')),
                'trunk_name' => $this->tenantNameById('trunks_trunks', $ctx, (string) ($row['trunk_id'] ?? '')),
                'priority' => (string) ($row['sort_order'] ?? $row['priority'] ?? ''),
            ],
            default => $this->stripId($row),
        };
    }

    private function tenantNameById(string $table, TenantContext $ctx, string $id, string $column = 'name'): string
    {
        if ($id === '') {
            return '';
        }
        $row = $this->factory->tenant($table, $ctx)->find($id);

        return $row ? (string) ($row[$column] ?? '') : '';
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbOutbound(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'route') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['outbound_routes'][$name]
                ?? $this->findIdByName('outbound_routes', $ctx, $name)
                ?? Ulid::generate();
            $idMaps['outbound_routes'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'priority' => (int) ($values['priority'] ?? 100),
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
                'emergency' => 0,
                'outbound_cid' => '',
                'cid_mode' => 'default',
                'record' => 'never',
            ];
        }
        if ($typeId === 'pattern') {
            $routeName = trim((string) ($values['route_name'] ?? ''));
            $pattern = trim((string) ($values['pattern'] ?? ''));
            $routeId = $idMaps['outbound_routes'][$routeName] ?? $this->findIdByName('outbound_routes', $ctx, $routeName);
            if ($routeId === null) {
                throw new RuntimeException('Unknown route name: ' . $routeName);
            }
            $id = $this->findChildId('outbound_patterns', $ctx, ['route_id' => $routeId, 'match_pattern' => $pattern]) ?? Ulid::generate();

            return [
                'id' => $id,
                'route_id' => $routeId,
                'match_pattern' => $pattern,
                'prepend' => '',
                'prefix_remove' => '',
                'strip_count' => 0,
                'sort_order' => 0,
            ];
        }
        $routeName = trim((string) ($values['route_name'] ?? ''));
        $trunkName = trim((string) ($values['trunk_name'] ?? ''));
        $routeId = $idMaps['outbound_routes'][$routeName] ?? $this->findIdByName('outbound_routes', $ctx, $routeName);
        $trunkId = $this->findIdByName('trunks_trunks', $ctx, $trunkName);
        if ($routeId === null) {
            throw new RuntimeException('Unknown route name: ' . $routeName);
        }
        if ($trunkId === null) {
            throw new RuntimeException('Unknown trunk name: ' . $trunkName);
        }
        $id = $this->findChildId('outbound_route_trunks', $ctx, ['route_id' => $routeId, 'trunk_id' => $trunkId]) ?? Ulid::generate();

        return [
            'id' => $id,
            'route_id' => $routeId,
            'trunk_id' => $trunkId,
            'sort_order' => (int) ($values['priority'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $match
     */
    private function findChildId(string $table, TenantContext $ctx, array $match): ?string
    {
        foreach ($this->factory->tenant($table, $ctx)->all() as $row) {
            $ok = true;
            foreach ($match as $k => $v) {
                if ((string) ($row[$k] ?? '') !== (string) $v) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    // --- ringgroups ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyRinggroups(string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        if ($typeId === 'group') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'strategy' => (string) ($row['strategy'] ?? ''),
                'ring_timeout' => (string) ($row['ring_time'] ?? $row['ring_timeout'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ];
        }

        return [
            'ringgroup_name' => $this->nameById('ringgroups', $src, (string) ($row['ringgroup_id'] ?? '')),
            'extension_number' => $this->extensionNumberById($ctx, (string) ($row['extension_id'] ?? '')),
            'priority' => (string) ($row['sort'] ?? $row['priority'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbRinggroups(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'group') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['ringgroups'][$name] ?? $this->findIdByName('ringgroups', $ctx, $name) ?? Ulid::generate();
            $idMaps['ringgroups'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'extension' => (string) ($values['extension'] ?? $name),
                'strategy' => (string) ($values['strategy'] ?? 'ringall'),
                'ring_time' => (int) ($values['ring_timeout'] ?? 20),
                'skip_busy' => 0,
                'destination_type' => 'hangup',
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
            ];
        }
        $rgName = trim((string) ($values['ringgroup_name'] ?? ''));
        $extNum = trim((string) ($values['extension_number'] ?? $values['number'] ?? ''));
        $rgId = $idMaps['ringgroups'][$rgName] ?? $this->findIdByName('ringgroups', $ctx, $rgName);
        $extId = $this->extensionIdByNumber($ctx, $extNum);
        if ($rgId === null) {
            throw new RuntimeException('Unknown ring group: ' . $rgName);
        }
        if ($extId === null) {
            throw new RuntimeException('Unknown extension number: ' . $extNum);
        }
        $id = $this->findChildId('ringgroup_members', $ctx, ['ringgroup_id' => $rgId, 'extension_id' => $extId]) ?? Ulid::generate();

        return [
            'id' => $id,
            'ringgroup_id' => $rgId,
            'extension_id' => $extId,
            'sort' => (int) ($values['priority'] ?? 0),
        ];
    }

    // --- queues ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyQueues(string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        if ($typeId === 'queue') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'strategy' => (string) ($row['strategy'] ?? ''),
                'timeout' => (string) ($row['timeout'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ];
        }
        if ($typeId === 'pause_reason') {
            return [
                'name' => (string) ($row['label'] ?? $row['name'] ?? ''),
                'reason' => (string) ($row['code'] ?? $row['reason'] ?? ''),
            ];
        }

        return [
            'queue_name' => $this->nameById('queues', $src, (string) ($row['queue_id'] ?? '')),
            'extension_number' => $this->extensionNumberById($ctx, (string) ($row['extension_id'] ?? '')),
            'penalty' => (string) ($row['penalty'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbQueues(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'queue') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['queues'][$name] ?? $this->findIdByName('queues', $ctx, $name) ?? Ulid::generate();
            $idMaps['queues'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'number' => (string) ($values['number'] ?? $name),
                'strategy' => (string) ($values['strategy'] ?? 'ringall'),
                'weight' => 0,
                'ringinuse' => 1,
                'retry' => 5,
                'timeout' => (int) ($values['timeout'] ?? 15),
                'timeoutrestart' => 0,
                'wrapuptime' => 0,
                'memberdelay' => 0,
                'maxlen' => 0,
                'joinempty' => 'yes',
                'leavewhenempty' => 'no',
                'servicelevel' => 60,
                'answer' => 0,
                'ring_instead' => 0,
                'reportholdtime' => 0,
                'recording' => 'never',
                'autopause' => 'no',
                'autopausebusy' => 0,
                'autopauseunavail' => 0,
                'autopausedelay' => 0,
                'penaltymemberslimit' => 0,
                'announce_frequency' => 0,
                'announce_holdtime' => 'no',
                'periodic_announce_frequency' => 0,
                'max_wait' => 0,
                'dest_timeout_type' => 'hangup',
                'dest_full_type' => 'hangup',
                'dest_empty_type' => 'hangup',
                'dest_key_type' => 'hangup',
                'penalty_wait' => 0,
                'penalty_min' => 0,
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
            ];
        }
        if ($typeId === 'pause_reason') {
            $code = trim((string) ($values['reason'] ?? $values['code'] ?? ''));
            $label = trim((string) ($values['name'] ?? $code));
            $id = $this->findIdByName('queue_pause_reasons', $ctx, $code, 'code') ?? Ulid::generate();

            return [
                'id' => $id,
                'code' => $code,
                'label' => $label,
                'sort' => 0,
            ];
        }
        $qName = trim((string) ($values['queue_name'] ?? ''));
        $extNum = trim((string) ($values['extension_number'] ?? ''));
        $qId = $idMaps['queues'][$qName] ?? $this->findIdByName('queues', $ctx, $qName);
        $extId = $this->extensionIdByNumber($ctx, $extNum);
        if ($qId === null) {
            throw new RuntimeException('Unknown queue: ' . $qName);
        }
        if ($extId === null) {
            throw new RuntimeException('Unknown extension number: ' . $extNum);
        }
        $id = $this->findChildId('queue_members', $ctx, ['queue_id' => $qId, 'extension_id' => $extId]) ?? Ulid::generate();

        return [
            'id' => $id,
            'queue_id' => $qId,
            'extension_id' => $extId,
            'mode' => 'static',
            'penalty' => (int) ($values['penalty'] ?? 0),
            'paused' => 0,
            'logged_in' => 1,
        ];
    }

    // --- paging ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyPaging(string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        if ($typeId === 'group') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'number' => (string) ($row['extension'] ?? $row['number'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ];
        }

        return [
            'group_name' => $this->nameById('page_groups', $src, (string) ($row['page_group_id'] ?? $row['group_id'] ?? '')),
            'extension_number' => $this->extensionNumberById($ctx, (string) ($row['extension_id'] ?? '')),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbPaging(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'group') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['page_groups'][$name] ?? $this->findIdByName('page_groups', $ctx, $name) ?? Ulid::generate();
            $idMaps['page_groups'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'extension' => (string) ($values['number'] ?? ''),
                'duplex' => 0,
                'busy_mode' => 'skip',
                'allow_transfer_in' => 0,
                'page_mode' => 'page',
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
            ];
        }
        $gName = trim((string) ($values['group_name'] ?? ''));
        $extNum = trim((string) ($values['extension_number'] ?? ''));
        $gId = $idMaps['page_groups'][$gName] ?? $this->findIdByName('page_groups', $ctx, $gName);
        $extId = $this->extensionIdByNumber($ctx, $extNum);
        if ($gId === null) {
            throw new RuntimeException('Unknown page group: ' . $gName);
        }
        if ($extId === null) {
            throw new RuntimeException('Unknown extension number: ' . $extNum);
        }
        $id = $this->findChildId('page_group_members', $ctx, ['page_group_id' => $gId, 'extension_id' => $extId]) ?? Ulid::generate();

        return [
            'id' => $id,
            'page_group_id' => $gId,
            'extension_id' => $extId,
            'sort' => 0,
        ];
    }

    // --- parking ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyParking(string $typeId, array $row, array $src): array
    {
        if ($typeId === 'lot') {
            $start = (int) ($row['slot_start'] ?? $row['start_space'] ?? 0);
            $count = (int) ($row['slot_count'] ?? 0);

            return [
                'name' => (string) ($row['name'] ?? ''),
                'start_space' => (string) $start,
                'end_space' => (string) ($count > 0 ? $start + $count - 1 : ($row['end_space'] ?? '')),
                'park_ext' => (string) ($row['lot_extension'] ?? $row['park_ext'] ?? ''),
            ];
        }

        return [
            'lot_name' => $this->nameById('parking_lots', $src, (string) ($row['lot_id'] ?? '')),
            'space' => (string) ($row['tenant_slot'] ?? $row['space'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbParking(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'lot') {
            $name = trim((string) ($values['name'] ?? ''));
            $start = (int) ($values['start_space'] ?? 701);
            $end = (int) ($values['end_space'] ?? $start);
            $id = $idMaps['parking_lots'][$name] ?? $this->findIdByName('parking_lots', $ctx, $name) ?? Ulid::generate();
            $idMaps['parking_lots'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'lot_extension' => (string) ($values['park_ext'] ?? ''),
                'slot_start' => $start,
                'slot_count' => max(1, $end - $start + 1),
                'parking_time' => 45,
                'comeback_dial_time' => 30,
                'find_slot' => 'next',
                'hints' => 1,
                'announce_slot' => 1,
                'comeback_to_parker' => 1,
                'destination_type' => 'hangup',
                'is_default' => 0,
                'visibility' => 'tenant',
                'enabled' => 1,
                'asterisk_space_start' => $start,
            ];
        }
        $lotName = trim((string) ($values['lot_name'] ?? ''));
        $space = trim((string) ($values['space'] ?? ''));
        $lotId = $idMaps['parking_lots'][$lotName] ?? $this->findIdByName('parking_lots', $ctx, $lotName);
        if ($lotId === null) {
            throw new RuntimeException('Unknown parking lot: ' . $lotName);
        }
        $id = $this->findChildId('parking_lot_spaces', $ctx, ['lot_id' => $lotId, 'tenant_slot' => $space]) ?? Ulid::generate();

        return [
            'id' => $id,
            'lot_id' => $lotId,
            'tenant_slot' => $space,
            'asterisk_space' => (int) $space,
        ];
    }

    // --- inbound ---

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function friendlyInbound(array $row, TenantContext $ctx): array
    {
        $dest = '';
        $type = (string) ($row['destination_type'] ?? '');
        $id = $row['destination_id'] !== null ? (string) $row['destination_id'] : null;
        if ($type !== '') {
            try {
                $dest = $this->destinations->labelFor($ctx, new DestinationRef($type, $id, $row['destination_arg'] !== null ? (string) $row['destination_arg'] : null));
            } catch (\Throwable) {
                $dest = (string) ($id ?? '');
            }
        }

        return [
            'name' => (string) ($row['name'] ?? ''),
            'did' => (string) ($row['did'] ?? ''),
            'cid_match' => (string) ($row['cid'] ?? $row['cid_match'] ?? ''),
            'destination_type' => $type,
            'destination' => $dest,
            'enabled' => !empty($row['enabled']) ? '1' : '0',
            'priority' => (string) ($row['priority'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbInbound(array $values, TenantContext $ctx, array &$idMaps): array
    {
        $name = trim((string) ($values['name'] ?? ''));
        $did = trim((string) ($values['did'] ?? ''));
        $id = $this->findChildId('inbound_routes', $ctx, ['name' => $name, 'did' => $did])
            ?? $this->findIdByName('inbound_routes', $ctx, $name)
            ?? Ulid::generate();
        $type = trim((string) ($values['destination_type'] ?? ''));
        $destLabel = trim((string) ($values['destination'] ?? $values['destination_id'] ?? ''));
        [$destId, $destArg] = $this->resolveDestination($ctx, $type, $destLabel);

        return [
            'id' => $id,
            'name' => $name,
            'did' => $did,
            'cid' => (string) ($values['cid_match'] ?? ''),
            'cid_priority' => 0,
            'priority' => (int) ($values['priority'] ?? 100),
            'destination_type' => $type,
            'destination_id' => $destId,
            'destination_arg' => $destArg,
            'record' => 'never',
            'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
        ];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function resolveDestination(TenantContext $ctx, string $type, string $label): array
    {
        if ($type === '' || $label === '') {
            return [null, null];
        }
        foreach ($this->destinations->catalog($ctx) as $cat) {
            if ((string) ($cat['type'] ?? '') !== $type) {
                continue;
            }
            foreach (is_array($cat['targets'] ?? null) ? $cat['targets'] : [] as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $tLabel = (string) ($t['label'] ?? '');
                $metaNum = (string) (($t['meta']['number'] ?? '') ?: '');
                if (strcasecmp($tLabel, $label) === 0
                    || ($metaNum !== '' && $metaNum === $label)
                    || str_starts_with(strtolower($tLabel), strtolower($label) . ' ')
                    || str_contains(strtolower($tLabel), ' ' . strtolower($label) . ' —')
                    || preg_match('/^ext\s+' . preg_quote($label, '/') . '\b/i', $tLabel) === 1
                ) {
                    return [(string) $t['id'], isset($t['arg']) ? (string) $t['arg'] : null];
                }
            }
        }
        foreach ($this->destinations->catalog($ctx) as $cat) {
            if ((string) ($cat['type'] ?? '') === $type && empty($cat['requires_target'])) {
                return [null, null];
            }
        }
        throw new RuntimeException('Unknown destination for type ' . $type . ': ' . $label);
    }

    // --- trunks ---

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbTrunks(array $values, TenantContext $ctx, array &$idMaps): array
    {
        $name = trim((string) ($values['name'] ?? ''));
        $existing = null;
        foreach ($this->factory->tenant('trunks_trunks', $ctx)->all() as $row) {
            if (strcasecmp((string) ($row['name'] ?? ''), $name) === 0) {
                $existing = $row;
                break;
            }
        }
        if ($existing === null) {
            throw new RuntimeException('Unknown trunk name (create trunks in the Trunks UI first): ' . $name);
        }
        $row = $existing;
        $row['host'] = (string) ($values['host'] ?? $row['host'] ?? '');
        $row['port'] = (int) ($values['port'] ?? $row['port'] ?? 5060);
        $row['transport'] = (string) ($values['transport'] ?? $row['transport'] ?? 'udp');
        if (array_key_exists('context', $values) && (string) $values['context'] !== '') {
            $row['context'] = (string) $values['context'];
        }
        $row['enabled'] = ((string) ($values['enabled'] ?? (!empty($row['enabled']) ? '1' : '0')) === '1') ? 1 : 0;
        if (array_key_exists('username', $values)) {
            $row['username'] = (string) $values['username'];
        }
        unset($row['tenant_id'], $row['created_at'], $row['updated_at']);

        return $row;
    }

    // --- ivr ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyIvr(string $typeId, array $row, array $src): array
    {
        if ($typeId === 'flow') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
            ];
        }
        if ($typeId === 'node') {
            return [
                'flow_name' => $this->nameById('ivr_flows', $src, (string) ($row['flow_id'] ?? '')),
                'name' => (string) ($row['label'] ?? $row['name'] ?? ''),
                'type' => (string) ($row['kind'] ?? $row['type'] ?? ''),
            ];
        }
        $from = '';
        $to = '';
        foreach (is_array($src['ivr_nodes'] ?? null) ? $src['ivr_nodes'] : [] as $n) {
            if (!is_array($n)) {
                continue;
            }
            if ((string) ($n['id'] ?? '') === (string) ($row['from_node_id'] ?? '')) {
                $from = (string) ($n['label'] ?? '');
            }
            if ((string) ($n['id'] ?? '') === (string) ($row['to_node_id'] ?? '')) {
                $to = (string) ($n['label'] ?? '');
            }
        }

        return [
            'flow_name' => $this->nameById('ivr_flows', $src, (string) ($row['flow_id'] ?? '')),
            'from_node' => $from,
            'to_node' => $to,
            'digit' => (string) ($row['match_key'] ?? $row['digit'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbIvr(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'flow') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['ivr_flows'][$name] ?? $this->findIdByName('ivr_flows', $ctx, $name) ?? Ulid::generate();
            $idMaps['ivr_flows'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'description' => '',
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
                'record' => 'never',
                'goal_destinations_json' => '[]',
            ];
        }
        if ($typeId === 'node') {
            $flowName = trim((string) ($values['flow_name'] ?? ''));
            $label = trim((string) ($values['name'] ?? ''));
            $flowId = $idMaps['ivr_flows'][$flowName] ?? $this->findIdByName('ivr_flows', $ctx, $flowName);
            if ($flowId === null) {
                throw new RuntimeException('Unknown IVR flow: ' . $flowName);
            }
            $id = $this->findChildId('ivr_nodes', $ctx, ['flow_id' => $flowId, 'label' => $label]) ?? Ulid::generate();
            $idMaps['ivr_nodes'][$flowName . "\0" . $label] = $id;

            return [
                'id' => $id,
                'flow_id' => $flowId,
                'kind' => (string) ($values['type'] ?? 'menu'),
                'label' => $label,
                'config_json' => '{}',
                'canvas_x' => 0,
                'canvas_y' => 0,
            ];
        }
        $flowName = trim((string) ($values['flow_name'] ?? ''));
        $from = trim((string) ($values['from_node'] ?? ''));
        $to = trim((string) ($values['to_node'] ?? ''));
        $flowId = $idMaps['ivr_flows'][$flowName] ?? $this->findIdByName('ivr_flows', $ctx, $flowName);
        $fromId = $idMaps['ivr_nodes'][$flowName . "\0" . $from] ?? $this->findChildId('ivr_nodes', $ctx, ['flow_id' => (string) $flowId, 'label' => $from]);
        $toId = $idMaps['ivr_nodes'][$flowName . "\0" . $to] ?? $this->findChildId('ivr_nodes', $ctx, ['flow_id' => (string) $flowId, 'label' => $to]);
        if ($flowId === null || $fromId === null || $toId === null) {
            throw new RuntimeException('Unknown IVR edge endpoints for flow ' . $flowName);
        }
        $digit = trim((string) ($values['digit'] ?? ''));
        $id = $this->findChildId('ivr_edges', $ctx, [
            'flow_id' => $flowId,
            'from_node_id' => $fromId,
            'to_node_id' => $toId,
            'match_key' => $digit,
        ]) ?? Ulid::generate();

        return [
            'id' => $id,
            'flow_id' => $flowId,
            'from_node_id' => $fromId,
            'to_node_id' => $toId,
            'match_key' => $digit,
        ];
    }

    // --- directory ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyDirectory(string $typeId, array $row, array $src, TenantContext $ctx): array
    {
        if ($typeId === 'contact') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'number' => (string) ($row['primary_number'] ?? $row['number'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
            ];
        }
        if ($typeId === 'list') {
            return ['name' => (string) ($row['name'] ?? '')];
        }
        if ($typeId === 'list_member') {
            $contact = '';
            $refId = (string) ($row['ref_id'] ?? $row['contact_id'] ?? '');
            foreach (is_array($src['directory_contacts'] ?? null) ? $src['directory_contacts'] : [] as $c) {
                if (is_array($c) && (string) ($c['id'] ?? '') === $refId) {
                    $contact = (string) ($c['primary_number'] ?? $c['name'] ?? '');
                    break;
                }
            }

            return [
                'list_name' => $this->nameById('directory_lists', $src, (string) ($row['list_id'] ?? '')),
                'contact' => $contact,
            ];
        }
        $login = '';
        $uid = (string) ($row['user_id'] ?? '');
        foreach ($this->factory->global('users_profiles')->all() as $p) {
            if ((string) $p['id'] !== $uid) {
                continue;
            }
            $aid = (string) ($p['auth_account_id'] ?? '');
            $acc = $aid !== '' ? $this->factory->global('auth_accounts')->find($aid) : null;
            $login = $acc ? (string) ($acc['username'] ?? '') : '';
            break;
        }
        $contact = '';
        $refId = (string) ($row['ref_id'] ?? $row['contact_id'] ?? '');
        foreach (is_array($src['directory_contacts'] ?? null) ? $src['directory_contacts'] : [] as $c) {
            if (is_array($c) && (string) ($c['id'] ?? '') === $refId) {
                $contact = (string) ($c['primary_number'] ?? $c['name'] ?? '');
                break;
            }
        }

        return ['login' => $login, 'contact' => $contact];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbDirectory(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'contact') {
            $number = trim((string) ($values['number'] ?? ''));
            $name = trim((string) ($values['name'] ?? $number));
            $id = $this->findChildId('directory_contacts', $ctx, ['primary_number' => $number])
                ?? $this->findIdByName('directory_contacts', $ctx, $name)
                ?? Ulid::generate();
            $idMaps['directory_contacts'][$number !== '' ? $number : $name] = $id;

            return [
                'id' => $id,
                'kind' => 'external',
                'name' => $name,
                'name_sort' => strtolower($name),
                'primary_number' => $number,
                'email' => (string) ($values['email'] ?? '') ?: null,
                'status' => 'active',
            ];
        }
        if ($typeId === 'list') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['directory_lists'][$name] ?? $this->findIdByName('directory_lists', $ctx, $name) ?? Ulid::generate();
            $idMaps['directory_lists'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'description' => '',
                'list_type' => 'custom',
                'visibility' => 'tenant',
                'status' => 'active',
            ];
        }
        if ($typeId === 'list_member') {
            $listName = trim((string) ($values['list_name'] ?? ''));
            $contactKey = trim((string) ($values['contact'] ?? ''));
            $listId = $idMaps['directory_lists'][$listName] ?? $this->findIdByName('directory_lists', $ctx, $listName);
            $contactId = $idMaps['directory_contacts'][$contactKey]
                ?? $this->findChildId('directory_contacts', $ctx, ['primary_number' => $contactKey])
                ?? $this->findIdByName('directory_contacts', $ctx, $contactKey);
            if ($listId === null || $contactId === null) {
                throw new RuntimeException('Unknown list/contact for directory member');
            }
            $id = $this->findChildId('directory_list_members', $ctx, ['list_id' => $listId, 'ref_id' => $contactId]) ?? Ulid::generate();

            return [
                'id' => $id,
                'list_id' => $listId,
                'ref_kind' => 'contact',
                'ref_id' => $contactId,
                'sort_order' => 0,
            ];
        }
        $login = trim((string) ($values['login'] ?? ''));
        $contactKey = trim((string) ($values['contact'] ?? ''));
        $userId = $this->userIdForLogin($login);
        $contactId = $idMaps['directory_contacts'][$contactKey]
            ?? $this->findChildId('directory_contacts', $ctx, ['primary_number' => $contactKey])
            ?? $this->findIdByName('directory_contacts', $ctx, $contactKey);
        if ($userId === null || $contactId === null) {
            throw new RuntimeException('Unknown login/contact for favorite');
        }
        $id = $this->findChildId('directory_favorites', $ctx, ['user_id' => $userId, 'ref_id' => $contactId]) ?? Ulid::generate();

        return [
            'id' => $id,
            'user_id' => $userId,
            'ref_kind' => 'contact',
            'ref_id' => $contactId,
            'sort_order' => 0,
        ];
    }

    private function userIdForLogin(string $login): ?string
    {
        if ($login === '') {
            return null;
        }
        $accountId = null;
        foreach ($this->factory->global('auth_accounts')->all() as $a) {
            if (strcasecmp((string) ($a['username'] ?? ''), $login) === 0) {
                $accountId = (string) $a['id'];
                break;
            }
        }
        if ($accountId === null) {
            return null;
        }
        foreach ($this->factory->global('users_profiles')->all() as $p) {
            if ((string) ($p['auth_account_id'] ?? '') === $accountId) {
                return (string) $p['id'];
            }
        }

        return null;
    }

    // --- businesshours ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyBusinesshours(string $typeId, array $row, array $src): array
    {
        if ($typeId === 'schedule' || $typeId === 'profile') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'timezone' => (string) ($row['timezone'] ?? ''),
            ];
        }

        return [
            'schedule_name' => $this->nameById('businesshours_schedules', $src, (string) ($row['schedule_id'] ?? '')),
            'day' => (string) ($row['weekday_start'] ?? $row['day'] ?? ''),
            'start_time' => (string) ($row['time_start'] ?? $row['start_time'] ?? ''),
            'end_time' => (string) ($row['time_finish'] ?? $row['end_time'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbBusinesshours(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'schedule') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps['businesshours_schedules'][$name] ?? $this->findIdByName('businesshours_schedules', $ctx, $name) ?? Ulid::generate();
            $idMaps['businesshours_schedules'][$name] = $id;

            return [
                'id' => $id,
                'name' => $name,
                'timezone' => (string) ($values['timezone'] ?? 'UTC'),
            ];
        }
        if ($typeId === 'profile') {
            $name = trim((string) ($values['name'] ?? ''));
            $id = $this->findIdByName('businesshours_profiles', $ctx, $name) ?? Ulid::generate();

            return [
                'id' => $id,
                'name' => $name,
                'timezone' => (string) ($values['timezone'] ?? 'UTC'),
            ];
        }
        $schedName = trim((string) ($values['schedule_name'] ?? ''));
        $schedId = $idMaps['businesshours_schedules'][$schedName] ?? $this->findIdByName('businesshours_schedules', $ctx, $schedName);
        if ($schedId === null) {
            throw new RuntimeException('Unknown schedule: ' . $schedName);
        }
        $day = trim((string) ($values['day'] ?? ''));
        $start = trim((string) ($values['start_time'] ?? ''));
        $end = trim((string) ($values['end_time'] ?? ''));
        $id = $this->findChildId('businesshours_schedule_intervals', $ctx, [
            'schedule_id' => $schedId,
            'weekday_start' => $day,
            'time_start' => $start,
            'time_finish' => $end,
        ]) ?? Ulid::generate();

        return [
            'id' => $id,
            'schedule_id' => $schedId,
            'time_start' => $start,
            'time_finish' => $end,
            'weekday_start' => $day,
            'weekday_finish' => $day,
            'mday_start' => '*',
            'mday_finish' => '*',
            'month_start' => '*',
            'month_finish' => '*',
            'sort_order' => 0,
        ];
    }

    // --- featurecodes ---

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbFeaturecodes(array $values, TenantContext $ctx, array &$idMaps): array
    {
        $key = trim((string) ($values['feature_key'] ?? $values['code_id'] ?? ''));
        $id = $this->findChildId('featurecodes_overrides', $ctx, ['feature_id' => $key]) ?? Ulid::generate();

        return [
            'id' => $id,
            'feature_id' => $key,
            'pattern' => (string) ($values['digits'] ?? ''),
            'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
        ];
    }

    // --- conferences ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyConferences(string $typeId, array $row, array $src): array
    {
        if ($typeId === 'room') {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'number' => (string) ($row['number'] ?? ''),
                'enabled' => !empty($row['enabled']) ? '1' : '0',
                'pin' => (string) ($row['pin'] ?? ''),
                'admin_pin' => (string) ($row['admin_pin'] ?? ''),
            ];
        }

        return [
            'room_number' => $this->nameById('conference_rooms', $src, (string) ($row['room_id'] ?? ''), 'number'),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbConferences(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if ($typeId === 'room') {
            $number = trim((string) ($values['number'] ?? ''));
            $id = $this->findIdByName('conference_rooms', $ctx, $number, 'number') ?? Ulid::generate();
            $idMaps['conference_rooms'][$number] = $id;

            return [
                'id' => $id,
                'name' => (string) ($values['name'] ?? $number),
                'number' => $number,
                'enabled' => ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0,
                'pin' => (string) ($values['pin'] ?? ''),
                'admin_pin' => (string) ($values['admin_pin'] ?? ''),
            ];
        }
        $roomNumber = trim((string) ($values['room_number'] ?? ''));
        $roomId = $idMaps['conference_rooms'][$roomNumber] ?? $this->findIdByName('conference_rooms', $ctx, $roomNumber, 'number');
        if ($roomId === null) {
            throw new RuntimeException('Unknown conference number: ' . $roomNumber);
        }

        return [
            'id' => Ulid::generate(),
            'room_id' => $roomId,
        ];
    }

    // --- callingpolicy ---

    /** @param array<string, mixed> $row @param array<string, mixed> $src @return array<string, mixed> */
    private function friendlyCallingpolicy(string $typeId, array $row, array $src): array
    {
        if (in_array($typeId, ['pin_list', 'account_list', 'policy'], true)) {
            return [
                'name' => (string) ($row['name'] ?? ''),
                'enabled' => array_key_exists('enabled', $row) ? (!empty($row['enabled']) ? '1' : '0') : '',
            ];
        }
        $listTable = $typeId === 'pin' ? 'calling_pin_lists' : 'calling_account_code_lists';

        return [
            'list_name' => $this->nameById($listTable, $src, (string) ($row['list_id'] ?? '')),
            'pin' => (string) ($row['pin'] ?? ''),
            'code' => (string) ($row['code'] ?? ''),
        ];
    }

    /** @param array<string, array<string, string>> $idMaps @param array<string, mixed> $values @return array<string, mixed> */
    private function dbCallingpolicy(string $typeId, array $values, TenantContext $ctx, array &$idMaps): array
    {
        if (in_array($typeId, ['pin_list', 'account_list', 'policy'], true)) {
            $table = match ($typeId) {
                'pin_list' => 'calling_pin_lists',
                'account_list' => 'calling_account_code_lists',
                default => 'calling_policies',
            };
            $name = trim((string) ($values['name'] ?? ''));
            $id = $idMaps[$table][$name] ?? $this->findIdByName($table, $ctx, $name) ?? Ulid::generate();
            $idMaps[$table][$name] = $id;
            $row = ['id' => $id, 'name' => $name];
            if ($typeId === 'policy') {
                $row['enabled'] = ((string) ($values['enabled'] ?? '1') === '1') ? 1 : 0;
            }

            return $row;
        }
        $listName = trim((string) ($values['list_name'] ?? ''));
        if ($typeId === 'pin') {
            $listId = $idMaps['calling_pin_lists'][$listName] ?? $this->findIdByName('calling_pin_lists', $ctx, $listName);
            if ($listId === null) {
                throw new RuntimeException('Unknown PIN list: ' . $listName);
            }

            return [
                'id' => Ulid::generate(),
                'list_id' => $listId,
                'pin' => (string) ($values['pin'] ?? ''),
            ];
        }
        $listId = $idMaps['calling_account_code_lists'][$listName] ?? $this->findIdByName('calling_account_code_lists', $ctx, $listName);
        if ($listId === null) {
            throw new RuntimeException('Unknown account code list: ' . $listName);
        }

        return [
            'id' => Ulid::generate(),
            'list_id' => $listId,
            'code' => (string) ($values['code'] ?? ''),
        ];
    }
}
