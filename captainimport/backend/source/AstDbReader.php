<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class AstDbReader
{
    /**
     * @return list<array{family: string, key: string, value: string}>
     */
    public function parseText(string $raw): array
    {
        $out = [];
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$left, $value] = array_map('trim', explode(':', $line, 2));
            $left = ltrim($left, '/');
            $parts = explode('/', $left, 2);
            $family = $parts[0];
            $key = $parts[1] ?? '';
            $out[] = ['family' => $family, 'key' => $key, 'value' => $value];
        }

        return $out;
    }

    /**
     * Flatten Core.json astdbConfigs[ext][field] = value.
     *
     * @param array<string, mixed> $byExtension
     * @return list<array{family: string, key: string, value: string}>
     */
    public function fromExtensionMap(array $byExtension): array
    {
        $out = [];
        foreach ($byExtension as $ext => $fields) {
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $field => $value) {
                $out[] = [
                    'family' => 'AMPUSER',
                    'key' => (string) $ext . '/' . (string) $field,
                    'value' => is_scalar($value) ? (string) $value : json_encode($value),
                ];
            }
        }

        return $out;
    }
}
