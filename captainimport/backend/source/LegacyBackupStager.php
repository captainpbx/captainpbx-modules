<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

/**
 * Stages the older backup layout: one full SQL dump of the configuration database, an AstDB text dump and
 * voicemail.conf, instead of per-module JSON files. Rows land in the same staging tables the newer layout uses,
 * so every mapper works on both.
 */
final class LegacyBackupStager
{
    /** Older databases name a few tables differently from the newer module files. */
    private const ALIASES = ['trunks' => 'core_trunks', 'incoming' => 'core_incoming'];

    /** Call log and event tables are never staged; the call log is read once at Go live. */
    private const NEVER = ['cdr', 'cel', 'staged_modules'];

    public function __construct(
        private readonly StagingDatabase $staging,
        private readonly SqlDumpReader $sql,
        private readonly AstDbReader $astdb,
        private readonly VoicemailConfReader $voicemail,
    ) {
    }

    /** True when the dump holds the call log database rather than configuration. Reads only the first 256 KB. */
    public function isCallLogDump(string $path): bool
    {
        $fh = @gzopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $head = (string) gzread($fh, 262144);
        gzclose($fh);
        if (preg_match('/Database:\s*`?asteriskcdrdb/i', $head) === 1) {
            return true;
        }

        return preg_match('/CREATE TABLE `?cdr`?\s*\(/i', $head) === 1
            && preg_match('/CREATE TABLE `?(users|devices|sip|ampusers)`?\s*\(/i', $head) !== 1;
    }

    /** @return int rows staged */
    public function stageSqlDump(\PDO $pdo, string $path): int
    {
        $tables = array_values(array_diff(StagingDatabase::TABLES, self::NEVER));
        $tables[] = 'modules';
        $n = 0;
        $modules = [];
        foreach ($this->sql->scan($path, $tables) as $hit) {
            $table = $hit['table'];
            $row = $hit['row'];
            if ($table === 'modules') {
                $name = strtolower(trim((string) ($row['modulename'] ?? '')));
                $on = (string) ($row['enabled'] ?? '1');
                if ($name !== '' && $on !== '0') {
                    $modules[$name] = true;
                }
                continue;
            }
            $this->staging->insert($pdo, self::ALIASES[$table] ?? $table, $row);
            $n++;
        }
        foreach (array_keys($modules) as $name) {
            $this->staging->insert($pdo, 'staged_modules', ['module' => $name]);
        }

        return $n;
    }

    /** @return int rows staged */
    public function stageAstDb(\PDO $pdo, string $raw): int
    {
        $n = 0;
        $forward = [];
        $dnd = false;
        foreach ($this->astdb->parseText($raw) as $entry) {
            $family = strtoupper($entry['family']);
            $key = $entry['key'];
            $value = $entry['value'];
            if ($family === 'AMPUSER' && str_contains($key, '/')) {
                [$ext, $field] = explode('/', $key, 2);
                $this->staging->insert($pdo, 'astdb', ['extension' => $ext, 'key' => $field, 'value' => $value]);
                $n++;
            } elseif (in_array($family, ['CF', 'CFB', 'CFU'], true) && $key !== '' && !str_contains($key, '/')) {
                $forward[$key][$family] = $value;
            } elseif ($family === 'CW' && $key !== '' && !str_contains($key, '/')) {
                $this->staging->insert($pdo, 'callwaiting_data', ['id' => $key, 'value' => $value]);
                $n++;
            } elseif ($family === 'DND' && $key !== '' && !str_contains($key, '/')) {
                $this->staging->insert($pdo, 'dnd_astdb', ['id' => $key, 'value' => $value]);
                $n++;
                $dnd = true;
            }
        }
        // Entries in these families prove the feature was in use, even if the module list was not in the dump.
        if ($forward !== []) {
            $this->staging->insert($pdo, 'staged_modules', ['module' => 'callforward']);
        }
        if ($dnd) {
            $this->staging->insert($pdo, 'staged_modules', ['module' => 'donotdisturb']);
        }
        foreach ($forward as $id => $numbers) {
            $this->staging->insert($pdo, 'callforward_data', [
                'id' => (string) $id,
                'CF' => $numbers['CF'] ?? '',
                'CFB' => $numbers['CFB'] ?? '',
                'CFU' => $numbers['CFU'] ?? '',
                'ringtimer' => '',
            ]);
            $n++;
        }

        return $n;
    }

    /** @return int mailboxes staged */
    public function stageVoicemailConf(\PDO $pdo, string $raw): int
    {
        $n = 0;
        foreach ($this->voicemail->parse($raw)['mailboxes'] as $box) {
            unset($box['options']);
            $this->staging->insert($pdo, 'voicemail_mailboxes', $box);
            $n++;
        }

        return $n;
    }
}
