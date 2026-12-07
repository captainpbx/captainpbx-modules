<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class ModuleJsonReader
{
    /**
     * @return array<string, mixed>
     */
    public function read(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('json_unreadable');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('json_invalid');
        }

        return $data;
    }

    /**
     * Flatten configs.* lists/tables into named row lists.
     *
     * @param array<string, mixed> $module
     * @return array<string, list<array<string, mixed>>>
     */
    public function tables(array $module): array
    {
        $configs = $module['configs'] ?? [];
        if (!is_array($configs)) {
            return [];
        }
        $out = [];
        $this->walk($configs, $out);

        return $out;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, list<array<string, mixed>>> $out
     */
    private function walk(array $node, array &$out): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value) && array_is_list($value) && ($value === [] || is_array($value[0] ?? null))) {
                $out[(string) $key] = array_values(array_filter($value, 'is_array'));
            } elseif (is_array($value) && !array_is_list($value)) {
                $this->walk($value, $out);
            }
        }
    }
}
