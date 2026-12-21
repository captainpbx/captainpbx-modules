<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\AsteriskOperations;
use CaptainPbx\CaptainCore\Asterisk\PjsipObjectInventory;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;
use CaptainPbx\Modules\CaptainForge\Config\CustomFiles;
use CaptainPbx\Modules\CaptainForge\Config\CustomFilesOverlay;
use CaptainPbx\Modules\CaptainForge\Config\SecretMask;

/** Own Asterisk settings: test, save, apply, and put the old text back when phones are lost. */
final class ConfigFileService
{
    public const KEEP_VERSIONS = 20;

    private readonly Records $files;
    private readonly Records $versions;

    public function __construct(
        RecordsFactory $factory,
        private readonly TransactionManager $tx,
        private readonly ForgeAccess $access,
        private readonly ConfigurationManager $config,
        private readonly CustomFilesOverlay $overlay,
        private readonly CustomFileRenderer $renderer,
        private readonly ConfigCheckService $checker,
        private readonly AsteriskOperations $asterisk,
        private readonly AmiClient $ami,
        private readonly AppLogger $log,
    ) {
        $this->files = $factory->global('captainforge_files');
        $this->versions = $factory->global('captainforge_versions');
    }

    /** @return array{files: list<array<string, mixed>>, available: list<string>} */
    public function list(): array
    {
        $this->access->read();
        $generated = $this->config->generateBase();
        $files = [];
        $used = [];
        foreach ($this->files->all() as $row) {
            $file = (string) $row['file'];
            if (!CustomFiles::has($file) || trim((string) $row['contents']) === '') {
                continue;
            }
            $used[$file] = true;
            $done = $this->renderer->render($file, (string) $row['contents'], CustomFilesOverlay::ours($file, $generated));
            $files[] = [
                'file' => $file,
                'left_out' => count($done->problems),
                'saved_by' => $row['saved_by'],
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }
        $order = array_flip(array_keys(CustomFiles::ALL));
        usort($files, static fn (array $a, array $b): int => $order[$a['file']] <=> $order[$b['file']]);

        return [
            'files' => $files,
            'available' => array_values(array_filter(array_keys(CustomFiles::ALL), static fn (string $f): bool => !isset($used[$f]))),
        ];
    }

    /** @return array<string, mixed> */
    public function get(string $file): array
    {
        $identity = $this->access->read();
        $this->assertFile($file);
        $row = $this->row($file);
        $text = (string) ($row['contents'] ?? '');
        $ours = CustomFilesOverlay::ours($file, $this->config->generateBase());

        return [
            'file' => $file,
            'contents' => $identity->platformReadonly ? SecretMask::text($file, $text) : $text,
            'version' => (int) ($row['version'] ?? 0),
            'saved_by' => $row['saved_by'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'can_undo' => $row !== null && $this->previous($file, (int) $row['version']) !== null,
            'problems' => $this->renderer->render($file, $text, $ours)->problems,
            'ours' => SecretMask::text($file, $ours),
        ];
    }

    /**
     * @return array<string, mixed> status: applied, blocked or warning
     */
    public function save(string $file, string $contents, int $version, bool $acceptWarnings): array
    {
        $identity = $this->access->write();
        $this->assertFile($file);
        $contents = rtrim(str_replace(["\r\n", "\r"], "\n", $contents));
        if (strlen($contents) > CustomFileRenderer::MAX_BYTES) {
            throw new ValidationException(['contents' => ['The text is too long. The limit is 32,000 characters.']]);
        }

        return $this->locked(function () use ($file, $contents, $version, $acceptWarnings, $identity): array {
            $row = $this->row($file);
            if ((int) ($row['version'] ?? 0) !== $version) {
                throw new ConflictException('Someone else changed this file. Reload the page to see the new text.');
            }
            $before = (string) ($row['contents'] ?? '');

            return $this->change($file, $contents, $acceptWarnings, $before, function () use ($file, $contents, $before, $version, $identity): void {
                $this->tx->run(function () use ($file, $contents, $before, $version, $identity): void {
                    if ($version === 0) {
                        $this->versions->insert(['file' => $file, 'version' => 1, 'contents' => $before, 'saved_by' => null]);
                    }
                    // Saving after an undo starts a new line of history.
                    foreach ($this->versions->where(['file' => $file]) as $old) {
                        if ((int) $old['version'] > max(1, $version)) {
                            $this->versions->forceDelete((string) $old['id']);
                        }
                    }
                    $next = max(1, $version) + 1;
                    $this->versions->insert(['file' => $file, 'version' => $next, 'contents' => $contents, 'saved_by' => $identity->username]);
                    $this->store($file, $contents, $next, $identity->username);
                    foreach ($this->versions->where(['file' => $file]) as $old) {
                        if ((int) $old['version'] <= $next - self::KEEP_VERSIONS) {
                            $this->versions->forceDelete((string) $old['id']);
                        }
                    }
                });
            }, $row);
        });
    }

    /** @return array<string, mixed> */
    public function undo(string $file, int $version): array
    {
        $identity = $this->access->write();
        $this->assertFile($file);

        return $this->locked(function () use ($file, $version, $identity): array {
            $row = $this->row($file);
            if ($row === null || (int) $row['version'] !== $version) {
                throw new ConflictException('Someone else changed this file. Reload the page to see the new text.');
            }
            $old = $this->previous($file, $version);
            if ($old === null) {
                throw new NotFoundException('There is no earlier version.');
            }
            $contents = (string) $old['contents'];

            return $this->change($file, $contents, true, (string) $row['contents'], function () use ($file, $contents, $old, $identity): void {
                $this->store($file, $contents, (int) $old['version'], $identity->username);
            }, $row);
        });
    }

    /**
     * @param array<string, mixed>|null $row the row as it was, to put back
     * @return array<string, mixed>
     */
    private function change(string $file, string $contents, bool $acceptWarnings, string $before, callable $store, ?array $row): array
    {
        $generated = $this->config->generateBase();
        $texts = [];
        foreach ($this->files->all() as $other) {
            $texts[(string) $other['file']] = (string) $other['contents'];
        }
        $problems = $this->renderer->render($file, $contents, CustomFilesOverlay::ours($file, $generated))->problems;
        if ($problems !== []) {
            return ['status' => 'blocked', 'problems' => array_map(static fn (array $p): array => $p + ['text' => ''], $problems), 'warnings' => []];
        }
        $texts[$file] = $before;
        $base = [...$generated, ...$this->overlay->build($generated, $texts)];
        $texts[$file] = $contents;
        $next = [...$generated, ...$this->overlay->build($generated, $texts)];
        $check = $this->checker->check($file, $base, $next);
        if (!$check['ok']) {
            return ['status' => 'blocked', 'problems' => $check['problems'], 'warnings' => $check['warnings']];
        }
        if ($check['warnings'] !== [] && !$acceptWarnings) {
            return ['status' => 'warning', 'problems' => [], 'warnings' => $check['warnings']];
        }
        $live = $this->expectedLive($generated);
        $store();
        try {
            $this->asterisk->applyFromCli(true);
            $lost = $this->lost($live);
        } catch (\Throwable $e) {
            $this->restore($file, $row);
            $this->log->error('CaptainForge', 'config.apply', 'Apply failed, old text put back', ['file' => $file, 'error' => $e->getMessage()]);

            return ['status' => 'blocked', 'problems' => [['code' => 'apply_failed', 'line' => 0, 'name' => '', 'text' => $e->getMessage()]], 'warnings' => []];
        }
        if ($lost !== []) {
            $this->restore($file, $row);
            $this->log->error('CaptainForge', 'config.apply', 'Phones were missing after apply, old text put back', ['file' => $file, 'lost' => count($lost)]);

            return ['status' => 'blocked', 'problems' => array_map(static fn (string $id): array => ['code' => 'phone_lost_live', 'line' => 0, 'name' => $id, 'text' => ''], $lost), 'warnings' => []];
        }
        $this->log->info('CaptainForge', 'config.apply', 'Own settings applied', ['file' => $file, 'lines' => substr_count($contents, "\n") + 1]);

        return ['status' => 'applied', 'problems' => [], 'warnings' => $check['warnings']];
    }

    /** @param array<string, mixed>|null $row */
    private function restore(string $file, ?array $row): void
    {
        if ($row === null) {
            foreach ($this->versions->where(['file' => $file]) as $old) {
                $this->versions->forceDelete((string) $old['id']);
            }
            foreach ($this->files->where(['file' => $file]) as $new) {
                $this->files->forceDelete((string) $new['id']);
            }
        } else {
            $this->store($file, (string) $row['contents'], (int) $row['version'], $row['saved_by']);
        }
        try {
            $this->asterisk->applyFromCli(true);
        } catch (\Throwable $e) {
            $this->log->error('CaptainForge', 'config.restore', 'Apply after restore failed', ['file' => $file, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Phones and trunks that are loaded now and should still be there afterwards.
     *
     * @param list<ConfigFragment> $generated
     * @return list<string>
     */
    private function expectedLive(array $generated): array
    {
        $wanted = [];
        foreach (PjsipObjectInventory::objects(CustomFilesOverlay::ours('pjsip', $generated)) as $object) {
            if ($object['type'] === 'endpoint') {
                $wanted[$object['id']] = true;
            }
        }

        return array_values(array_filter(array_map(strval(...), array_keys($this->ami->endpointStates())), static fn (string $id): bool => isset($wanted[$id])));
    }

    /**
     * @param list<string> $expected
     * @return list<string>
     */
    private function lost(array $expected): array
    {
        $missing = $expected;
        // A module reload needs a moment before Asterisk lists every phone again.
        for ($try = 0; $try < 8 && $missing !== []; $try++) {
            if ($try > 0) {
                usleep(400_000);
            }
            $missing = array_values(array_diff($expected, array_map(strval(...), array_keys($this->ami->endpointStates()))));
        }

        return array_slice($missing, 0, 50);
    }

    private function store(string $file, string $contents, int $version, ?string $by): void
    {
        $data = ['file' => $file, 'contents' => $contents, 'version' => $version, 'saved_by' => $by];
        $row = $this->row($file);
        if ($row === null) {
            $this->files->insert($data);
        } else {
            $this->files->update((string) $row['id'], $data);
        }
    }

    /** @return array<string, mixed>|null */
    private function row(string $file): ?array
    {
        return $this->files->where(['file' => $file])[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function previous(string $file, int $version): ?array
    {
        $found = null;
        foreach ($this->versions->where(['file' => $file]) as $row) {
            if ((int) $row['version'] < $version && ($found === null || (int) $row['version'] > (int) $found['version'])) {
                $found = $row;
            }
        }

        return $found;
    }

    private function assertFile(string $file): void
    {
        if (!CustomFiles::has($file)) {
            throw new NotFoundException('Unknown file');
        }
    }

    /**
     * One change at a time: the test and the live system share folders.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        $dir = rtrim($this->config->outputDirectory(), '/') . '-check';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the check folder');
        }
        $lock = fopen($dir . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ConflictException('Another change is being applied. Try again in a moment.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
