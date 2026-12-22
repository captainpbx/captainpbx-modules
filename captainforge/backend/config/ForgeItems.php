<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Module\ModuleManager;

/** The saved scripts and dialplan pieces, as the config writers and the IVR need them. */
final class ForgeItems
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ModuleManager $modules,
    ) {
    }

    /** @return list<array<string, mixed>> oldest first; nothing while the module is off */
    public function all(?string $kind = null): array
    {
        if (!$this->modules->isEnabled('captainforge')) {
            return [];
        }
        $rows = array_map(self::plain(...), $this->factory->global('captainforge_items')->where($kind === null ? [] : ['kind' => $kind]));
        usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $rows;
    }

    /** @return array<string, true> ids of the items that one organization may use although not everyone may */
    public function sharedWith(string $organizationId): array
    {
        $out = [];
        foreach ($this->factory->global('captainforge_shares')->where(['organization_id' => $organizationId]) as $row) {
            $out[(string) $row['item_id']] = true;
        }

        return $out;
    }

    /** The context that runs an item and hands over its answer. */
    public static function context(string $id): string
    {
        return 'captain-forge-' . strtolower($id);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function plain(array $row): array
    {
        $json = static fn (mixed $v): array => is_array($v) ? $v : (is_string($v) && $v !== '' ? (array) json_decode($v, true) : []);

        return [
            'id' => (string) $row['id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'way' => (string) $row['way'],
            'language' => $row['language'] === null ? null : (string) $row['language'],
            'contents' => (string) ($row['contents'] ?? ''),
            'settings' => $json($row['settings_json'] ?? null),
            'secret' => (string) ($row['secret'] ?? ''),
            'results' => array_values(array_map(strval(...), $json($row['results_json'] ?? null))),
            'time_limit' => (int) $row['time_limit'],
            'everyone' => (bool) $row['everyone'],
            'version' => (int) $row['version'],
            'saved_by' => $row['saved_by'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
