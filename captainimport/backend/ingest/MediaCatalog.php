<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Ingest;

final class MediaCatalog
{
    /** @var list<string> */
    private const STOCK_STEMS = [
        'macroform-cold_day',
        'macroform-robot_dity',
        'macroform-the_simplicity',
        'manolo_camp-morning_coffee',
        'renoise-moognoodle',
        'reno_project-system',
        'silence',
    ];

    /** @var list<string> */
    private const AUDIO_EXT = ['wav', 'gsm', 'ulaw', 'alaw', 'sln', 'sln16', 'g722', 'mp3', 'wav16'];

    /**
     * @return array{kind: string, archive: string, rel: string, language: string, class: string, base: string, ext: string, stock: bool, skip: bool}|null
     */
    public function describe(string $archivePath): ?array
    {
        $path = str_replace('\\', '/', $archivePath);
        $path = preg_replace('#^\./+#', '', $path) ?? $path;
        $lower = strtolower($path);
        $marker = 'files/var/lib/asterisk/';
        $at = strpos($lower, $marker);
        if ($at === false) {
            return null;
        }
        $rel = substr($path, $at + strlen($marker));
        $relLower = strtolower($rel);
        if (str_contains($rel, '..')) {
            return null;
        }
        $baseName = basename($rel);
        if ($baseName === '' || str_starts_with($baseName, '.')) {
            return null;
        }
        $stem = strtolower(pathinfo($baseName, PATHINFO_FILENAME));
        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        $skip = $this->skippedName($stem, $baseName);
        if (str_starts_with($relLower, 'sounds/')) {
            if (!preg_match('#^sounds/([^/]+)/custom/(.+)$#i', $rel, $m)) {
                return null;
            }
            if (!in_array($ext, self::AUDIO_EXT, true)) {
                return null;
            }

            return [
                'kind' => 'sound',
                'archive' => $path,
                'rel' => $rel,
                'language' => $m[1],
                'class' => '',
                'base' => $stem,
                'ext' => $ext,
                'stock' => false,
                'skip' => $skip,
            ];
        }
        if (!str_starts_with($relLower, 'moh/')) {
            return null;
        }
        $inside = substr($rel, 4);
        if ($inside === '' || str_ends_with($inside, '/')) {
            return null;
        }
        $class = str_contains($inside, '/') ? explode('/', $inside, 2)[0] : '';
        if (!in_array($ext, self::AUDIO_EXT, true) && !$skip) {
            $skip = true;
        }

        return [
            'kind' => 'moh',
            'archive' => $path,
            'rel' => $rel,
            'language' => '',
            'class' => $class,
            'base' => $stem,
            'ext' => $ext,
            'stock' => in_array($stem, self::STOCK_STEMS, true),
            'skip' => $skip,
        ];
    }

    public function customerFile(array $entry): bool
    {
        return empty($entry['stock']) && empty($entry['skip']);
    }

    private function skippedName(string $stem, string $baseName): bool
    {
        foreach (['license', 'credits', 'changes', 'copying', 'changelog', 'readme'] as $prefix) {
            if ($stem === $prefix || str_starts_with($stem, $prefix . '-') || str_starts_with($stem, $prefix . '.')) {
                return true;
            }
        }

        return str_contains(strtolower($baseName), 'asterisk-moh-opsound');
    }
}
