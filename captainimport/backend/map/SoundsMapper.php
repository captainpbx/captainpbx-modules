<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class SoundsMapper
{
    /** One recording often comes in several formats. Best sound first. */
    private const FORMATS = ['wav16', 'sln16', 'wav', 'g722', 'sln', 'ulaw', 'alaw', 'mp3', 'gsm'];

    public function __construct(
        private readonly ?DestinationTranslator $destinations = null,
    ) {
    }
    /**
     * @param list<array<string, mixed>> $recordings
     * @param list<array<string, mixed>> $announcements
     * @param list<array<string, mixed>> $music
     * @param list<array<string, mixed>> $media
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $recordings, array $announcements, array $music, array $media = []): array
    {
        $items = [];
        $prompts = [];
        foreach ($recordings as $row) {
            $id = $this->id($row, 'id');
            $name = $this->text($row, 'displayname', 'description', 'name');
            $filename = trim((string) ($row['filename'] ?? ''));
            $parts = $this->parts($filename);
            if ($name === '' && $parts === []) {
                continue;
            }
            $sequence = count($parts) > 1;
            if ($parts === []) {
                $parts = [''];
            }
            foreach ($parts as $i => $part) {
                $key = $i === 0 ? 'prompt:' . $id : 'prompt:' . $id . ':' . ($i + 1);
                $label = $name !== '' ? $name : $part;
                if ($i > 0) {
                    $label .= ' ' . ($i + 1);
                }
                $file = $part === '' ? null : $this->soundFile($part, $media);
                $missing = $file === null;
                $issues = [];
                if ($missing) {
                    $issues[] = ['severity' => 'warning', 'code' => 'sound_missing', 'field' => 'filename'];
                }
                if ($sequence) {
                    $issues[] = ['severity' => 'info', 'code' => 'recording_sequence', 'field' => 'filename'];
                }
                $payload = [
                    'source_id' => $key,
                    'name' => $this->clip($label, 128),
                    'description' => $this->clip($this->text($row, 'description'), 255),
                    'filename' => $this->clip($part, 128),
                    'audio_status' => $missing ? 'missing' : 'ready',
                ];
                if ($file !== null && trim((string) ($file['local'] ?? '')) !== '') {
                    $payload['media_path'] = (string) $file['local'];
                }
                $items[] = $this->item('prompt', $key, $payload, 'new', $issues);
                $prompts[$id] = true;
            }
        }
        foreach ($announcements as $row) {
            $id = $this->id($row, 'announcement_id');
            $recording = trim((string) ($row['recording_id'] ?? $row['recording'] ?? ''));
            $name = $this->text($row, 'description', 'displayname', 'name');
            if ($name === '') {
                $name = 'Announcement ' . $id;
            }
            $issues = [['severity' => 'info', 'code' => 'dest_later', 'field' => 'destination']];
            $status = 'new';
            if ($recording === '' || !isset($prompts[$recording])) {
                $issues[] = ['severity' => 'warning', 'code' => 'sound_missing', 'field' => 'prompt_ref'];
                $status = 'skip';
            }
            $rawDest = trim((string) ($row['postdest'] ?? $row['destination'] ?? ''));
            $translated = ($this->destinations ?? new DestinationTranslator())->translate($rawDest);
            $payload = [
                'source_id' => 'announcement:' . $id,
                'name' => $this->clip($name, 128),
                'prompt_ref' => $recording !== '' ? 'prompt:' . $recording : '',
                'allow_skip' => $this->truthy($row['allowskip'] ?? $row['allow_skip'] ?? false),
            ];
            if ($rawDest !== '') {
                $payload = array_merge($payload, ($this->destinations ?? new DestinationTranslator())->fields($translated));
                $payload['dest_source'] = $rawDest;
                $issues = array_merge($issues, $translated['issues']);
            }
            $items[] = $this->item('announcement', 'announcement:' . $id, $payload, $status, $issues);
        }
        $seen = [];
        $defaultSet = false;
        $fileClasses = [];
        foreach ($music as $row) {
            $type = strtolower(trim((string) ($row['type'] ?? 'files')));
            $id = $this->id($row, 'id');
            $name = $this->text($row, 'category', 'name');
            if ($name === '') {
                continue;
            }
            if (in_array($type, ['application', 'custom'], true)) {
                $items[] = $this->item('moh_class', 'moh:' . $id, [
                    'source_id' => 'moh:' . $id,
                    'name' => $this->clip($name, 128),
                ], 'skip', [['severity' => 'info', 'code' => 'streaming_moh', 'field' => 'type']]);
                continue;
            }
            $key = $this->slug($name);
            if ($key === '') {
                $key = 'music';
            }
            if (isset($seen[$key])) {
                $key = $this->clip($key . '-' . $id, 64);
            }
            $seen[$key] = true;
            $isDefault = $key === 'default' || !$defaultSet;
            if ($isDefault) {
                $defaultSet = true;
            }
            $files = $this->mohFiles($key, $isDefault, $media);
            $issues = [];
            if ($files === []) {
                $issues[] = ['severity' => 'info', 'code' => 'builtin_moh', 'field' => 'files'];
            }
            $fileClasses[] = $this->item('moh_class', 'moh:' . $id, [
                'source_id' => 'moh:' . $id,
                'name' => $this->clip($name, 128),
                'class_key' => $key,
                'sort' => $this->truthy($row['random'] ?? false) ? 'random' : 'alpha',
                'is_default' => $isDefault,
                'enabled' => true,
                'files' => $files,
            ], 'new', $issues);
        }
        if ($fileClasses !== []) {
            $hasDefault = false;
            foreach ($fileClasses as $item) {
                if (!empty($item['payload']['is_default']) && $item['payload']['class_key'] === 'default') {
                    $hasDefault = true;
                }
            }
            if ($hasDefault) {
                foreach ($fileClasses as $i => $item) {
                    if (($item['payload']['class_key'] ?? '') !== 'default') {
                        $fileClasses[$i]['payload']['is_default'] = false;
                    }
                }
            }
        }

        $known = [];
        foreach ($fileClasses as $item) {
            $known[(string) ($item['payload']['class_key'] ?? '')] = true;
        }
        foreach ($media as $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? '') !== 'moh' || !empty($entry['skip']) || !empty($entry['stock'])) {
                continue;
            }
            $class = trim((string) ($entry['class'] ?? ''));
            if ($class === '') {
                continue;
            }
            $key = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($class)) ?? '', '-');
            if ($key === '' || isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $fileClasses[] = $this->item('moh_class', 'moh:' . $key, [
                'source_id' => 'moh:' . $key,
                'name' => $this->clip($class, 128),
                'class_key' => $key,
                'sort' => 'alpha',
                'is_default' => false,
                'enabled' => true,
                'files' => $this->mohFiles($key, false, $media),
            ], 'new', []);
        }

        return array_merge($items, $fileClasses);
    }

    /**
     * @param list<array<string, mixed>> $media
     * @return array<string, mixed>|null
     */
    private function soundFile(string $part, array $media): ?array
    {
        $norm = strtolower(str_replace('\\', '/', trim($part)));
        $base = strtolower(pathinfo($norm, PATHINFO_FILENAME));
        $prefer = ['en_gb', 'en_us', 'en'];
        $hits = [];
        foreach ($media as $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? '') !== 'sound' || !empty($entry['skip'])) {
                continue;
            }
            $entryBase = strtolower((string) ($entry['base'] ?? ''));
            $rel = strtolower((string) ($entry['rel'] ?? ''));
            $match = $entryBase !== '' && $entryBase === $base;
            if (!$match && $norm !== '') {
                $match = str_ends_with($rel, '/' . $norm)
                    || str_ends_with($rel, '/' . $norm . '.' . strtolower((string) ($entry['ext'] ?? '')))
                    || str_contains($rel, '/custom/' . $base . '.');
            }
            if ($match) {
                $hits[] = $entry;
            }
        }
        if ($hits === []) {
            return null;
        }
        usort($hits, function (array $a, array $b) use ($prefer): int {
            $la = strtolower((string) ($a['language'] ?? ''));
            $lb = strtolower((string) ($b['language'] ?? ''));
            $pa = array_search($la, $prefer, true);
            $pb = array_search($lb, $prefer, true);
            $pa = $pa === false ? 99 : $pa;
            $pb = $pb === false ? 99 : $pb;

            return [$pa, $this->formatRank($a)] <=> [$pb, $this->formatRank($b)];
        });

        return $hits[0];
    }

    /**
     * @param list<array<string, mixed>> $media
     * @return list<array{path: string, name: string}>
     */
    private function mohFiles(string $classKey, bool $isDefault, array $media): array
    {
        $out = [];
        foreach ($media as $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? '') !== 'moh' || !empty($entry['skip']) || !empty($entry['stock'])) {
                continue;
            }
            $local = trim((string) ($entry['local'] ?? ''));
            if ($local === '') {
                continue;
            }
            $class = strtolower(trim((string) ($entry['class'] ?? '')));
            $slug = $class === '' ? '' : trim(preg_replace('/[^a-z0-9]+/', '-', $class) ?? '', '-');
            $root = $class === '';
            if ($root) {
                if (!$isDefault && $classKey !== 'default') {
                    continue;
                }
            } elseif ($slug !== $classKey) {
                continue;
            }
            $track = strtolower(dirname((string) ($entry['rel'] ?? '')) . '/' . (string) ($entry['base'] ?? 'track'));
            $rank = $this->formatRank($entry);
            if (isset($out[$track]) && $out[$track]['rank'] <= $rank) {
                continue;
            }
            $out[$track] = [
                'path' => $local,
                'name' => (string) ($entry['base'] ?? 'track') . '.wav',
                'rank' => $rank,
            ];
        }

        return array_map(static fn (array $file): array => ['path' => $file['path'], 'name' => $file['name']], array_values($out));
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function formatRank(array $entry): int
    {
        $rank = array_search(strtolower((string) ($entry['ext'] ?? '')), self::FORMATS, true);

        return $rank === false ? count(self::FORMATS) : (int) $rank;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function id(array $row, string $prefer): string
    {
        $id = trim((string) ($row[$prefer] ?? $row['id'] ?? ''));

        return $id !== '' ? $id : 'row';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function text(array $row, string ...$keys): string
    {
        foreach ($keys as $key) {
            $raw = $row[$key] ?? '';
            if (!is_scalar($raw)) {
                continue;
            }
            $value = trim((string) $raw);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** @return list<string> */
    private function parts(string $filename): array
    {
        if ($filename === '') {
            return [];
        }
        $out = [];
        foreach (explode('&', $filename) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    private function truthy(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim((string) $value));

        return in_array($text, ['1', 'true', 'yes', 'on'], true);
    }

    private function slug(string $name): string
    {
        $slug = strtolower($name);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    private function clip(string $value, int $max): string
    {
        if (strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $kind, string $key, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => $kind,
            'natural_key' => $key,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
