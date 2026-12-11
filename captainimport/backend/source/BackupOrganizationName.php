<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

use CaptainPbx\Modules\CaptainImport\Ingest\StreamingTarReader;

/**
 * Suggests an organization name from a legacy backup. Empty when the backup has none.
 */
final class BackupOrganizationName
{
    public function __construct(
        private readonly StreamingTarReader $tar,
    ) {
    }

    public function suggest(string $path): string
    {
        if (!is_file($path)) {
            return '';
        }
        $ident = '';
        $host = '';
        try {
            foreach ($this->tar->entries($path) as $entry) {
                if ($entry['type'] !== 'file') {
                    continue;
                }
                $base = strtolower(basename((string) $entry['name']));
                if ($base === 'framework.json' && $entry['size'] > 0 && $entry['size'] <= 2_000_000) {
                    $ident = $this->systemIdent(($entry['read'])());
                } elseif ($base === 'sysadmin.json' && $entry['size'] > 0 && $entry['size'] <= 2_000_000) {
                    $host = $this->hostname(($entry['read'])());
                } else {
                    $sink = fopen('php://temp', 'w+b');
                    if ($sink !== false) {
                        ($entry['readTo'])($sink);
                        fclose($sink);
                    }
                }
                if ($ident !== '') {
                    break;
                }
            }
        } catch (\Throwable) {
            return '';
        }
        $name = $ident !== '' ? $ident : $host;

        return $this->clean($name);
    }

    private function systemIdent(string $json): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return '';
        }
        $settings = $data['configs']['settings'] ?? null;
        if (!is_array($settings)) {
            return '';
        }
        foreach ($settings as $key => $value) {
            if (is_string($key) && str_ends_with(strtoupper($key), '_SYSTEM_IDENT') && is_scalar($value)) {
                return trim((string) $value);
            }
        }

        return '';
    }

    private function hostname(string $json): string
    {
        $data = json_decode($json, true);
        $rows = $data['configs']['tables']['sysadmin_options'] ?? null;
        if (!is_array($rows)) {
            return '';
        }
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['key'] ?? '') !== 'hostname') {
                continue;
            }

            return trim((string) ($row['value'] ?? ''));
        }

        return '';
    }

    private function clean(string $name): string
    {
        $name = trim($name);
        if ($name === '' || strcasecmp($name, 'localhost') === 0) {
            return '';
        }
        if (strlen($name) > 128) {
            $name = substr($name, 0, 128);
        }

        return $name;
    }
}
