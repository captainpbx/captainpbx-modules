<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

final class ArchiveClassifier
{
    public function classify(string $path): string
    {
        $p = str_replace('\\', '/', strtolower($path));
        $p = preg_replace('#^\./+#', '', $p) ?? $p;
        if (str_starts_with($p, 'customdir/var/spool/asterisk/backup/')
            || str_contains($p, '/var/spool/asterisk/backup/')) {
            return 'nested_backup';
        }
        if ($p === 'metadata.json' || str_ends_with($p, '/metadata.json')) {
            return 'metadata';
        }
        if (str_starts_with($p, 'modulejson/') || str_contains($p, '/modulejson/')) {
            return 'config_json';
        }
        if (str_ends_with($p, 'voicemail.conf')) {
            return 'voicemail_conf';
        }
        if (preg_match('#(^|/)mysql-[^/]+\.sql(\.gz)?$#', $p) === 1
            || str_ends_with($p, 'asterisk.sql')
            || str_ends_with($p, 'asterisk.sql.gz')) {
            return 'config_db';
        }
        if (preg_match('#^files/tmp/[^/]*_dump/#', $p) === 1) {
            if (str_contains($p, 'cdr_dump') || preg_match('/cdr\.sql(\.gz)?$/', $p) === 1) {
                return 'cdr_db';
            }

            return 'config_db';
        }
        if (str_contains($p, 'asteriskcdrdb') || preg_match('/cdr\.sql(\.gz)?$/', $p) === 1) {
            return 'cdr_db';
        }
        if (str_starts_with($p, 'files/var/spool/asterisk/voicemail/')) {
            return 'vm';
        }
        if (str_starts_with($p, 'files/var/spool/asterisk/monitor/')) {
            return 'recording';
        }
        if (preg_match('#^files/var/lib/asterisk/sounds/[^/]+/custom/#', $p) === 1) {
            return 'sound';
        }
        if (str_starts_with($p, 'files/var/lib/asterisk/moh/')) {
            return 'moh';
        }
        if (str_starts_with($p, 'customdir/')) {
            if (str_ends_with($p, 'extensions_custom.conf') || str_contains($p, '/custom.conf')) {
                return 'custom_conf';
            }

            return 'custom_tree';
        }
        if (str_contains($p, 'astdb')) {
            return 'astdb';
        }

        return 'other';
    }
}
