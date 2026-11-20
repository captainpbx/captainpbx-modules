<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '004';
    }

    public function description(): string
    {
        return 'transcript_path';
    }

    /**
     * @return list<string>
     */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('captainai_conversations')) {
            return;
        }
        if ($schema->hasColumn('captainai_conversations', 'vcon_path')
            && !$schema->hasColumn('captainai_conversations', 'transcript_path')) {
            $schema->renameColumn('captainai_conversations', 'vcon_path', 'transcript_path');
        }
        if (!$schema->hasColumn('captainai_conversations', 'transcript_path')) {
            return;
        }
        foreach ($schema->select('SELECT id, transcript_path AS path FROM captainai_conversations WHERE transcript_path IS NOT NULL AND transcript_path <> \'\'') as $row) {
            $id = (string) ($row['id'] ?? '');
            $path = (string) ($row['path'] ?? '');
            if ($id === '' || $path === '') {
                continue;
            }
            $next = str_replace('/captainai/vcon/', '/captainai/transcript/', $path);
            if ($next !== $path) {
                $dir = dirname($next);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                if (is_file($path)) {
                    @rename($path, $next);
                }
                $sidecar = preg_replace('/\.json$/', '.deepgram.json', $path);
                $sidecarNext = preg_replace('/\.json$/', '.deepgram.json', $next);
                if (is_string($sidecar) && is_string($sidecarNext) && is_file($sidecar)) {
                    @rename($sidecar, $sidecarNext);
                }
                $schema->execute(
                    'UPDATE captainai_conversations SET transcript_path = ? WHERE id = ?',
                    [$next, $id],
                );
                $path = $next;
            }
            $this->dropLegacyKey($path);
        }
    }

    private function dropLegacyKey(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return;
        }
        if (!is_array($decoded) || !array_key_exists('vcon', $decoded)) {
            return;
        }
        unset($decoded['vcon']);
        if (!isset($decoded['format'])) {
            $decoded['format'] = 'transcript';
        }
        $json = json_encode($decoded, JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            file_put_contents($path, $json);
        }
    }
};
