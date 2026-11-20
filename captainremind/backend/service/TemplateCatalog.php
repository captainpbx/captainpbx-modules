<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

/**
 * Ready-made reminder types, one JSON file per template in remind/templates/. Adding an industry
 * is a new file; nothing else changes.
 */
final class TemplateCatalog
{
    /** Display order of industries in the setup wizard. */
    public const INDUSTRIES = [
        'healthcare', 'dental', 'pharmacy', 'veterinary', 'care', 'finance', 'insurance', 'education',
        'field-service', 'automotive', 'beauty', 'legal', 'real-estate', 'hospitality', 'government',
        'utilities', 'staffing', 'logistics', 'any',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $cache = null;

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $items = array_values($this->load());
        $order = array_flip(self::INDUSTRIES);
        usort($items, static function (array $a, array $b) use ($order): int {
            $ia = $order[(string) ($a['industry'] ?? 'any')] ?? 99;
            $ib = $order[(string) ($b['industry'] ?? 'any')] ?? 99;

            return $ia <=> $ib ?: strcmp((string) $a['name'], (string) $b['name']);
        });

        return $items;
    }

    /** @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        return $this->load()[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private function load(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $this->cache = [];
        foreach (glob(dirname(__DIR__, 2) . '/templates/*.json') ?: [] as $file) {
            $raw = file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data) || !isset($data['key'], $data['name'], $data['script'], $data['keys'])) {
                continue;
            }
            $this->cache[(string) $data['key']] = $data;
        }

        return $this->cache;
    }
}
