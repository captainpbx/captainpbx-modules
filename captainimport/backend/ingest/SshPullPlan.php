<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;

/**
 * Allowlisted remote paths for an SSH pull. The system agent repeats this list.
 */
final class SshPullPlan
{
    /** @var list<string> */
    public const FULL = [
        '/etc/asterisk/voicemail.conf',
        '/etc/asterisk/*custom*.conf',
        '/var/spool/asterisk/voicemail',
        '/var/spool/asterisk/monitor',
        '/var/lib/asterisk/sounds',
        '/var/lib/asterisk/moh',
    ];

    /** Voicemail, recordings, and (via the database verb) call history. */
    /** @var list<string> */
    public const DELTA = [
        '/var/spool/asterisk/voicemail',
        '/var/spool/asterisk/monitor',
    ];

    /**
     * @return array{mode: string, paths: list<string>, newer_than: string, databases: list<string>}
     */
    public static function request(string $mode, string $marker = ''): array
    {
        if ($mode === 'delta') {
            return [
                'mode' => 'delta',
                'paths' => self::DELTA,
                'newer_than' => self::marker($marker),
                'databases' => ['asteriskcdrdb'],
            ];
        }
        if ($mode !== 'full') {
            throw new ValidationException(['mode' => ['invalid']]);
        }

        return [
            'mode' => 'full',
            'paths' => self::FULL,
            'newer_than' => '',
            'databases' => ['asterisk', 'asteriskcdrdb'],
        ];
    }

    public static function marker(string $marker): string
    {
        $marker = trim($marker);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $marker) !== 1) {
            throw new ValidationException(['sync' => ['no_pull']]);
        }

        return $marker;
    }

    /**
     * @param list<string> $paths
     */
    public static function assertAllowlisted(array $paths, string $mode): void
    {
        $allowed = array_fill_keys($mode === 'delta' ? self::DELTA : self::FULL, true);
        if ($paths === []) {
            throw new ValidationException(['paths' => ['invalid']]);
        }
        foreach ($paths as $path) {
            if (!isset($allowed[$path])) {
                throw new ValidationException(['paths' => ['denied']]);
            }
        }
    }
}
