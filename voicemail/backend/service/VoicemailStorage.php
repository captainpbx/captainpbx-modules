<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

/**
 * Tenant-scoped voicemail filesystem paths under CAPTAIN_DATADIR.
 */
final class VoicemailStorage
{
    public function dataRoot(): string
    {
        $env = getenv('CAPTAIN_DATADIR');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }

        return '/var/lib/captainpbx';
    }

    public function tenantVoicemailRoot(string $tenantId): string
    {
        return $this->dataRoot() . '/tenants/' . $tenantId . '/voicemail';
    }

    public function extensionRoot(string $tenantId, string $extensionId): string
    {
        return $this->tenantVoicemailRoot($tenantId) . '/' . $extensionId;
    }

    public function messagesDir(string $tenantId, string $extensionId): string
    {
        return $this->extensionRoot($tenantId, $extensionId) . '/messages';
    }

    public function ensureMessagesDir(string $tenantId, string $extensionId): string
    {
        $dir = $this->messagesDir($tenantId, $extensionId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create voicemail directory: ' . $dir);
        }

        return $dir;
    }

    public function greetingsDir(string $tenantId, string $extensionId): string
    {
        return $this->extensionRoot($tenantId, $extensionId) . '/greetings';
    }

    public function ensureGreetingsDir(string $tenantId, string $extensionId): string
    {
        $dir = $this->greetingsDir($tenantId, $extensionId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create greeting directory: ' . $dir);
        }

        return $dir;
    }

    /**
     * Asterisk mailbox greeting filenames (VoiceMail / VoiceMailMain).
     *
     * @var array<string, string>
     */
    public const GREETING_SLOTS = [
        'unavailable' => 'unavail',
        'busy' => 'busy',
        'name' => 'greet',
        'temporary' => 'temp',
    ];

    public function greetingRelpath(string $extensionId, string $slot): string
    {
        return $extensionId . '/greetings/' . $slot . '.wav';
    }

    /**
     * Live Asterisk greeting file in the mailbox spool, if present.
     */
    public function asteriskSpoolGreeting(string $tenantSlug, string $number, string $asteriskSlot): ?string
    {
        $dir = $this->asteriskSpoolMailbox($tenantSlug, $number);
        foreach ([$asteriskSlot . '.wav', $asteriskSlot . '.WAV'] as $name) {
            $path = $dir . '/' . $name;
            if (@is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public function absolutePath(string $tenantId, string $relpath): string
    {
        $relpath = ltrim(str_replace(['..', "\0"], '', $relpath), '/');
        $base = $this->tenantVoicemailRoot($tenantId);
        $full = $base . '/' . $relpath;
        $realBase = realpath($base) ?: $base;
        $realFull = realpath($full) ?: $full;
        if (!str_starts_with($realFull, rtrim($realBase, '/'))) {
            throw new \RuntimeException('Invalid voicemail path');
        }

        return $full;
    }

    public function asteriskContext(string $tenantSlug): string
    {
        return 'vm-' . $tenantSlug;
    }

    public const ASTERISK_FOLDERS = [
        'inbox' => 'INBOX',
        'old' => 'Old',
        'work' => 'Work',
        'family' => 'Family',
        'friends' => 'Friends',
    ];

    public function asteriskSpoolMailbox(string $tenantSlug, string $number): string
    {
        $spool = getenv('CAPTAIN_ASTERISK_SPOOL') ?: '/var/spool/asterisk';

        return rtrim($spool, '/') . '/voicemail/' . $this->asteriskContext($tenantSlug) . '/' . $number;
    }

    public function asteriskSpoolInbox(string $tenantSlug, string $number): string
    {
        return $this->asteriskSpoolFolder($tenantSlug, $number, 'inbox');
    }

    public function asteriskSpoolFolder(string $tenantSlug, string $number, string $folder): string
    {
        $name = self::ASTERISK_FOLDERS[MessageService::normalizeFolder($folder)] ?? 'INBOX';

        return $this->asteriskSpoolMailbox($tenantSlug, $number) . '/' . $name;
    }

    /**
     * Resolve msgNNNN basename for a stored token (basename or msg_id).
     */
    public function asteriskBasenameForToken(string $tenantSlug, string $number, string $folder, string $token): ?string
    {
        $dir = $this->asteriskSpoolFolder($tenantSlug, $number, $folder);
        // @ - open_basedir / missing spool must not become ErrorException under APP_DEBUG.
        if (!@is_dir($dir)) {
            return null;
        }
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        if (preg_match('/^msg\d+$/', $token) === 1 && @is_file($dir . '/' . $token . '.txt')) {
            return $token;
        }
        foreach (@glob($dir . '/msg*.txt') ?: [] as $txt) {
            foreach (@file($txt, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^msg_id\s*=\s*(.+)$/i', trim((string) $line), $m) === 1
                    && trim($m[1]) === $token) {
                    return preg_replace('/\.txt$/', '', basename($txt)) ?: null;
                }
            }
        }

        return null;
    }

    /**
     * Move one Asterisk msgNNNN.* set between mailbox folders (INBOX → Old, etc.).
     * Best-effort: PHP may not own /var/spool/asterisk.
     */
    public function moveAsteriskMessage(string $tenantSlug, string $number, string $asteriskMsg, string $fromFolder, string $toFolder): void
    {
        $base = basename($asteriskMsg);
        if ($base === '' || $fromFolder === $toFolder) {
            return;
        }
        $srcDir = $this->asteriskSpoolFolder($tenantSlug, $number, $fromFolder);
        $dstDir = $this->asteriskSpoolFolder($tenantSlug, $number, $toFolder);
        // @ - open_basedir / missing spool must not become ErrorException under APP_DEBUG.
        if (!@is_dir($srcDir)) {
            return;
        }
        $files = $this->asteriskMessageFiles($srcDir, $base);
        if ($files === []) {
            return;
        }
        if (!@is_dir($dstDir) && !@mkdir($dstDir, 0770, true) && !@is_dir($dstDir)) {
            return;
        }
        $outBase = $this->freeAsteriskBasename($dstDir, preg_match('/^msg\d+$/', $base) === 1 ? $base : 'msg0000');
        foreach ($files as $src) {
            $ext = '';
            $name = basename($src);
            $dot = strpos($name, '.');
            if ($dot !== false) {
                $ext = substr($name, $dot);
            }
            $dst = $dstDir . '/' . $outBase . $ext;
            if ($src === $dst) {
                continue;
            }
            if (is_file($dst)) {
                continue;
            }
            @rename($src, $dst);
        }
    }

    /**
     * Where one message is on the phone now. The person may have moved it there.
     * A bare file name is only trusted with the right time: Asterisk reuses file names.
     *
     * @return array{folder: string, base: string, msg_id: string}|null
     */
    public function findAsteriskMessage(string $tenantSlug, string $number, string $token, int $receivedAt): ?array
    {
        $root = $this->asteriskSpoolMailbox($tenantSlug, $number);
        $isFile = preg_match('/^msg\d+$/', $token) === 1;
        foreach ([...array_values(self::ASTERISK_FOLDERS), 'Urgent'] as $folder) {
            foreach (@glob($root . '/' . $folder . '/msg*.txt') ?: [] as $txt) {
                $base = basename($txt, '.txt');
                $text = (string) @file_get_contents($txt);
                $id = preg_match('/^msg_id\s*=\s*(\S+)/mi', $text, $m) === 1 ? $m[1] : '';
                $time = preg_match('/^origtime\s*=\s*(\d+)/mi', $text, $m) === 1 ? (int) $m[1] : 0;
                if ($isFile ? ($base === $token && $time > 0 && $time === $receivedAt) : ($token !== '' && $id === $token)) {
                    return ['folder' => $folder, 'base' => $base, 'msg_id' => $id];
                }
            }
        }

        return null;
    }

    /** Fallback without the phone system. Works only where PHP may write to the spool. */
    public function unlinkAsteriskMessage(string $tenantSlug, string $number, string $folder, string $base): void
    {
        foreach (@glob($this->asteriskSpoolMailbox($tenantSlug, $number) . '/' . $folder . '/' . $base . '.*') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * @return list<string>
     */
    private function asteriskMessageFiles(string $dir, string $token): array
    {
        if (preg_match('/^msg\d+$/', $token) === 1) {
            return array_values(@glob($dir . '/' . $token . '.*') ?: []);
        }
        foreach (@glob($dir . '/msg*.txt') ?: [] as $txt) {
            $hit = false;
            foreach (@file($txt, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^msg_id\s*=\s*(.+)$/i', trim((string) $line), $m) === 1
                    && trim($m[1]) === $token) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
            $stem = preg_replace('/\.txt$/', '', basename($txt)) ?? '';

            return array_values(@glob($dir . '/' . $stem . '.*') ?: []);
        }

        return [];
    }

    private function freeAsteriskBasename(string $dir, string $preferred): string
    {
        if (preg_match('/^msg\d+$/', $preferred) === 1 && !@is_file($dir . '/' . $preferred . '.txt')) {
            return $preferred;
        }
        $n = 0;
        while (@is_file($dir . '/' . sprintf('msg%04d', $n) . '.txt')) {
            ++$n;
        }

        return sprintf('msg%04d', $n);
    }
}
