<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Asterisk\AsteriskOperations;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationUsage;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\PasswordConfirmation;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainForge\Config\CustomFilesOverlay;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItems;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItemsOverlay;
use CaptainPbx\Modules\CaptainForge\Config\SecretMask;
use CaptainPbx\Modules\CaptainForge\Dialplan\DialplanText;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Scripts and dialplan pieces: list, save, try, delete. */
final class ItemService
{
    public const KEEP_VERSIONS = 20;

    private readonly Records $rows;
    private readonly Records $shares;
    private readonly Records $versions;

    /** @param iterable<DestinationUsage> $usages */
    public function __construct(
        RecordsFactory $factory,
        private readonly TransactionManager $tx,
        private readonly ForgeAccess $access,
        private readonly ForgeItems $items,
        private readonly ForgeItemsOverlay $overlay,
        private readonly CustomFilesOverlay $files,
        private readonly ConfigurationManager $config,
        private readonly ConfigCheckService $checker,
        private readonly ForgeLock $lock,
        private readonly AsteriskOperations $asterisk,
        private readonly ApplyState $applyState,
        private readonly TenantLookup $tenants,
        private readonly ScriptRunner $runner,
        private readonly PasswordConfirmation $passwords,
        private readonly SecretBox $box,
        private readonly AppLogger $log,
        #[AutowireIterator('captain.destination_usage')]
        private readonly iterable $usages,
    ) {
        $this->rows = $factory->global('captainforge_items');
        $this->shares = $factory->global('captainforge_shares');
        $this->versions = $factory->global('captainforge_item_versions');
    }

    /** @return array{items: list<array<string, mixed>>, organizations: list<array{id: string, name: string}>, languages: list<string>|null} */
    public function list(string $kind): array
    {
        $this->access->read();
        $organizations = $this->organizations();
        $known = array_column($organizations, 'name', 'id');
        $items = [];
        foreach ($this->items->all($kind) as $item) {
            $items[] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'way' => $item['way'],
                'language' => $item['language'],
                'results' => $item['results'],
                'everyone' => $item['everyone'],
                'organizations' => count(array_intersect_key($known, array_flip($this->sharedTo($item['id'])))),
                'saved_by' => $item['saved_by'],
                'updated_at' => $item['updated_at'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $languages = $kind === 'agi' ? ($this->runner->ask(['op' => 'languages'])['languages'] ?? null) : null;

        return ['items' => $items, 'organizations' => $organizations, 'languages' => $languages];
    }

    /** @return array<string, mixed> */
    public function get(string $kind, string $id): array
    {
        $identity = $this->access->read();
        $item = $this->item($kind, $id);
        $previous = null;
        foreach ($this->versions->where(['item_id' => $id]) as $row) {
            if ((int) $row['version'] === $item['version'] - 1) {
                $body = $row['body_json'];
                $previous = is_string($body) ? json_decode($body, true) : $body;
            }
        }
        $out = [
            'id' => $item['id'],
            'name' => $item['name'],
            'way' => $item['way'],
            'language' => $item['language'],
            'contents' => $item['contents'],
            'settings' => (object) $item['settings'],
            'has_secret' => $item['secret'] !== '',
            'results' => $item['results'],
            'time_limit' => $item['time_limit'],
            'everyone' => $item['everyone'],
            'organizations' => $this->sharedTo($id),
            'version' => $item['version'],
            'saved_by' => $item['saved_by'],
            'updated_at' => $item['updated_at'],
            'used_by' => $this->usedBy($kind, $id),
            'previous' => $previous,
        ];
        if ($identity->platformReadonly) {
            $out['contents'] = SecretMask::text('', $out['contents']);
            $out['settings'] = (object) (isset($item['settings']['codes']) ? ['codes' => ['••••']] + $item['settings'] : $item['settings']);
            $out['previous'] = null;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> status: applied, saved (not live yet), blocked or warning
     */
    public function save(string $kind, ?string $id, array $payload, string $ip): array
    {
        $identity = $this->access->write();
        $clean = ItemRules::clean($kind, $payload);
        $this->confirm($kind, $payload, $ip);

        return $this->lock->run(function () use ($kind, $id, $payload, $clean, $identity): array {
            $before = $id === null ? null : $this->item($kind, $id);
            if ($before !== null && $before['version'] !== (int) ($payload['version'] ?? 0)) {
                throw new ConflictException('Someone else changed this. Reload the page to see the new version.');
            }
            $others = array_values(array_filter($this->items->all($kind), static fn (array $x): bool => $x['id'] !== $id));
            foreach ($others as $other) {
                if (mb_strtolower($other['name']) === mb_strtolower($clean['name'])) {
                    throw new ValidationException(['name' => ['This name is used already.']]);
                }
            }
            [$everyone, $organizations] = $this->who($payload);
            if ($before !== null && !$everyone) {
                $this->assertNotTakenAway($kind, $before['id'], $organizations);
            }
            $warnings = [];
            if ($kind === 'dialplan' && ($before === null || $before['contents'] !== $clean['contents'])) {
                $check = $this->checkDialplan($clean['name'], $clean['contents'], $others);
                if ($check['problems'] !== []) {
                    return ['status' => 'blocked', 'problems' => $check['problems'], 'warnings' => $check['warnings']];
                }
                $warnings = $check['warnings'];
                if ($warnings !== [] && empty($payload['accept_warnings'])) {
                    return ['status' => 'warning', 'problems' => [], 'warnings' => $warnings];
                }
            }
            $version = ($before['version'] ?? 0) + 1;
            $data = [
                'kind' => $kind,
                'name' => $clean['name'],
                'way' => $clean['way'],
                'language' => $clean['language'],
                'contents' => $clean['contents'],
                'settings_json' => json_encode((object) $clean['settings'], JSON_THROW_ON_ERROR),
                'secret' => $this->secret($payload, $before),
                'results_json' => json_encode($clean['results'], JSON_THROW_ON_ERROR),
                'time_limit' => $clean['time_limit'],
                'everyone' => $everyone ? 1 : 0,
                'version' => $version,
                'saved_by' => $identity->username,
            ];
            $saved = $this->tx->run(function () use ($id, $data, $clean, $version, $organizations, $everyone, $identity): string {
                if ($id === null) {
                    $id = $this->rows->insert($data);
                } else {
                    $this->rows->update($id, $data);
                }
                $this->versions->insert(['item_id' => $id, 'version' => $version, 'body_json' => json_encode($clean, JSON_THROW_ON_ERROR), 'saved_by' => $identity->username]);
                foreach ($this->versions->where(['item_id' => $id]) as $old) {
                    if ((int) $old['version'] <= $version - self::KEEP_VERSIONS) {
                        $this->versions->forceDelete((string) $old['id']);
                    }
                }
                $this->clearShares($id);
                foreach ($everyone ? [] : $organizations as $organization) {
                    $this->shares->insert(['item_id' => $id, 'organization_id' => $organization]);
                }

                return $id;
            });
            $live = $this->apply($kind . '.save', $clean['name']);

            return ['status' => $live ? 'applied' : 'saved', 'id' => $saved, 'problems' => [], 'warnings' => $warnings];
        });
    }

    public function delete(string $kind, string $id): bool
    {
        $this->access->write();

        return $this->lock->run(function () use ($kind, $id): bool {
            $item = $this->item($kind, $id);
            $used = $this->usedBy($kind, $id);
            if ($used !== []) {
                throw new ConflictException('It is still used here: ' . implode(', ', array_map(static fn (array $u): string => $u['place'] . ' (' . $u['organization'] . ')', array_slice($used, 0, 10))) . '. Remove it there first.');
            }
            $this->tx->run(function () use ($id): void {
                $this->clearShares($id);
                foreach ($this->versions->where(['item_id' => $id]) as $old) {
                    $this->versions->forceDelete((string) $old['id']);
                }
                $this->rows->forceDelete($id);
            });

            return $this->apply($kind . '.delete', $item['name']);
        });
    }

    /**
     * Runs a script as it is on the screen, without a call and without saving.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function try(array $payload): array
    {
        $identity = $this->access->write();
        $clean = ItemRules::clean('agi', ['name' => 'Try', 'results' => []] + $payload);
        $id = is_string($payload['id'] ?? null) ? $payload['id'] : '';
        $before = $id === '' ? null : $this->item('agi', $id);
        $item = $clean + ['id' => $id === '' ? 'try' : $id, 'secret' => (string) $this->secret($payload, $before)];
        $text = static fn (string $key): string => is_scalar($payload[$key] ?? null) ? mb_substr(trim((string) $payload[$key]), 0, 80) : '';
        $this->log->info('CaptainForge', 'agi.try', 'Script tried', ['name' => $before['name'] ?? '', 'by' => $identity->username]);
        $reply = $this->runner->ask([
            'op' => 'try',
            'item' => $this->overlay->script($item),
            'caller' => $text('caller'),
            'dialed' => $text('dialed'),
            'digits' => $text('digits'),
        ], $clean['time_limit'] + 10);
        if ($reply === null) {
            throw new ConflictException('The script service does not answer. Check AGI scripts under Services.');
        }

        return array_intersect_key($reply, array_flip(['state', 'result', 'reason', 'refused', 'ms', 'log'])) + ['values' => (object) ($reply['values'] ?? [])];
    }

    /** @return list<array<string, mixed>> the last calls, newest first */
    public function runs(string $id): array
    {
        $identity = $this->access->read();
        $this->item('agi', $id);

        return $identity->platformReadonly ? [] : array_values($this->runner->ask(['op' => 'runs', 'id' => $id])['runs'] ?? []);
    }

    /**
     * Context names nobody may use again.
     *
     * @param list<array<string, mixed>> $others
     * @return array<string, true>
     */
    public function takenContexts(array $others): array
    {
        $texts = array_column($others, 'contents');
        foreach ($this->config->generateBase() as $fragment) {
            if ($fragment->filename === 'extensions_captain.conf') {
                $texts[] = $fragment->contents;
            }
        }
        $out = [];
        foreach ($texts as $text) {
            foreach (DialplanText::contexts((string) $text) as $name) {
                $out[strtolower($name)] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $others
     * @return array{problems: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    private function checkDialplan(string $name, string $text, array $others): array
    {
        $taken = $this->takenContexts($others);
        $first = DialplanText::check($text, $taken);
        if ($first['problems'] !== []) {
            return $first;
        }
        $generated = $this->config->generateBase();
        $generated = [...$generated, ...$this->files->overlay($generated)];
        $texts = array_column($others, 'contents', 'name');
        $base = ForgeItemsOverlay::dialplan($texts);
        // The new text comes last, so the lines of the others stay where they are.
        $check = $this->checker->check('extensions', [...$generated, $base], [...$generated, ForgeItemsOverlay::dialplan($texts + [$name => $text])], substr_count($base->contents, "\n") + 2);
        if (!$check['ok']) {
            return $check;
        }
        $second = DialplanText::check($text, $taken, $check['applications']);

        return ['problems' => $second['problems'], 'warnings' => [...$second['warnings'], ...$check['warnings']]];
    }

    private function apply(string $event, string $name): bool
    {
        try {
            $this->asterisk->applyFromCli(true);
        } catch (\Throwable $e) {
            $this->applyState->markPending();
            $this->log->error('CaptainForge', $event, 'Saved, but Apply failed', ['name' => $name, 'error' => $e->getMessage()]);

            return false;
        }
        $this->log->info('CaptainForge', $event, 'Saved and applied', ['name' => $name]);

        return true;
    }

    /** @param array<string, mixed> $payload */
    private function confirm(string $kind, array $payload, string $ip): void
    {
        // Dialplan can do everything Asterisk can, including starting programs.
        if ($kind === 'dialplan' && !$this->passwords->confirm(is_string($payload['password'] ?? null) ? $payload['password'] : '', $ip)) {
            throw new ValidationException(['password' => ['This is not your password.']]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $before
     */
    private function secret(array $payload, ?array $before): ?string
    {
        if (!is_string($payload['secret'] ?? null)) {
            return ($before['secret'] ?? '') === '' ? null : $before['secret'];
        }
        $secret = trim($payload['secret']);
        if (strlen($secret) > 2000 || preg_match('/[^\x20-\x7e]/', $secret) === 1) {
            throw new ValidationException(['secret' => ['Use plain letters, numbers and signs, up to 2,000 characters.']]);
        }

        return $secret === '' ? null : $this->box->encrypt($secret);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{bool, list<string>}
     */
    private function who(array $payload): array
    {
        if (($payload['everyone'] ?? true) !== false) {
            return [true, []];
        }
        $known = array_column($this->organizations(), 'name', 'id');
        $out = [];
        foreach (is_array($payload['organizations'] ?? null) ? $payload['organizations'] : [] as $id) {
            if (is_string($id) && isset($known[$id])) {
                $out[$id] = $id;
            }
        }
        if ($out === []) {
            throw new ValidationException(['organizations' => ['Choose at least one organization.']]);
        }

        return [false, array_values($out)];
    }

    /** @param list<string> $keep */
    private function assertNotTakenAway(string $kind, string $id, array $keep): void
    {
        $lost = array_filter($this->usedBy($kind, $id), static fn (array $u): bool => !in_array($u['organization_id'], $keep, true));
        if ($lost !== []) {
            throw new ValidationException(['organizations' => ['It is still used here: ' . implode(', ', array_map(static fn (array $u): string => $u['place'] . ' (' . $u['organization'] . ')', array_slice($lost, 0, 10))) . '.']]);
        }
    }

    /** @return list<array{organization_id: string, organization: string, place: string}> */
    private function usedBy(string $kind, string $id): array
    {
        $out = [];
        foreach ($this->organizations() as $organization) {
            $context = TenantContext::forTenant($organization['id']);
            foreach ($this->usages as $usage) {
                foreach ($usage->usedBy($context, $kind, $id) as $place) {
                    $out[] = ['organization_id' => $organization['id'], 'organization' => $organization['name'], 'place' => $place];
                }
            }
        }

        return $out;
    }

    /** @return list<array{id: string, name: string}> */
    private function organizations(): array
    {
        $out = array_map(fn (array $t): array => ['id' => $t['id'], 'name' => $this->tenants->name($t['id']) ?? $t['slug']], $this->tenants->activeTenants());
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** @return list<string> */
    private function sharedTo(string $id): array
    {
        return array_map(static fn (array $s): string => (string) $s['organization_id'], $this->shares->where(['item_id' => $id]));
    }

    private function clearShares(string $id): void
    {
        foreach ($this->shares->where(['item_id' => $id]) as $row) {
            $this->shares->forceDelete((string) $row['id']);
        }
    }

    /** @return array<string, mixed> */
    private function item(string $kind, string $id): array
    {
        $row = $this->rows->find($id);
        if ($row === null || (string) $row['kind'] !== $kind) {
            throw new NotFoundException($kind === 'agi' ? 'Unknown script' : 'Unknown dialplan');
        }

        return ForgeItems::plain($row);
    }
}
