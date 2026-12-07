<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

use CaptainPbx\Modules\CaptainImport\Ingest\ArchiveClassifier;
use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;

final class FormatDetector
{
    public function __construct(
        private readonly StreamingTarReader $tar,
        private readonly ArchiveClassifier $classifier,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function detect(string $archivePath): array
    {
        $classes = [];
        $modules = [];
        $hasMeta = false;
        $hasMysql = false;
        $sourceVersion = null;
        $bytes = is_file($archivePath) ? (int) filesize($archivePath) : 0;
        foreach ($this->tar->entries($archivePath) as $entry) {
            $class = $this->classifier->classify($entry['name']);
            $classes[$class] = ($classes[$class] ?? 0) + 1;
            if ($entry['type'] === 'skip') {
                $classes['skipped_link'] = ($classes['skipped_link'] ?? 0) + 1;
            }
            if ($class === 'metadata') {
                $hasMeta = true;
                if ($entry['type'] === 'file' && $entry['size'] > 0 && $entry['size'] <= 1_048_576) {
                    $sourceVersion = $this->versionFromMetadata(($entry['read'])());
                }
            } elseif ($class === 'config_db' && str_contains(strtolower($entry['name']), 'mysql-')) {
                $hasMysql = true;
            } elseif ($class === 'config_json') {
                $modules[] = basename($entry['name'], '.json');
            }
        }
        $format = 'unknown';
        if ($hasMeta || $modules !== []) {
            $format = 'A';
        } elseif ($hasMysql) {
            $format = 'B';
        }

        return [
            'format' => $format,
            'source_version' => $sourceVersion,
            'archive_bytes' => $bytes,
            'classes' => $classes,
            'modules' => $modules,
            'skipped' => $this->tar->skipped(),
        ];
    }

    private function versionFromMetadata(string $json): ?string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        foreach (['version', 'framework', 'fwver', 'backup_version'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key]) && (string) $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        return null;
    }
}
