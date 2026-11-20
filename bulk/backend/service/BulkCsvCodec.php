<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Service;

use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use RuntimeException;

/**
 * Friendly CSV ↔ tables.json for Captain Bulk (tenant sheets only).
 *
 * Headers use operator labels. "Record type" maps to the sheet record type.
 * Tenant is never a CSV column - the selected tenant is injected by BulkService.
 */
final class BulkCsvCodec
{
    public const RECORD_TYPE_LABEL = 'Record type';

    /**
     * @param array<string, mixed> $tablesPayload tables.json body (tenant slice)
     */
    public function encode(array $tablesPayload, BulkSheet $sheet): string
    {
        $header = [self::RECORD_TYPE_LABEL];
        foreach ($sheet->fields as $field) {
            $header[] = $field->label;
        }

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Cannot open CSV buffer');
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, ',', '"', '\\');

        $tenants = is_array($tablesPayload['tenants'] ?? null) ? $tablesPayload['tenants'] : [];
        foreach ($tenants as $tables) {
            if (!is_array($tables)) {
                continue;
            }
            foreach ($sheet->recordTypes as $type) {
                $list = is_array($tables[$type->table] ?? null) ? $tables[$type->table] : [];
                foreach ($list as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $line = [$type->label];
                    foreach ($sheet->fields as $field) {
                        if ($field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                            $line[] = '';
                            continue;
                        }
                        $line[] = $this->cell($row[$field->key] ?? null);
                    }
                    fputcsv($out, $line, ',', '"', '\\');
                }
            }
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        if ($csv === false) {
            throw new RuntimeException('Cannot read CSV buffer for ' . $sheet->packId);
        }

        return $csv;
    }

    /**
     * Decode friendly CSV into preview rows (not yet tables.json).
     *
     * @return array{
     *   rows: list<array{record_type: string, table: string, values: array<string, mixed>, errors: list<string>}>,
     *   columns: list<array{key: string, label: string, required: bool}>
     * }
     */
    public function decodeToPreview(string $csv, BulkSheet $sheet): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $in = fopen('php://temp', 'r+');
        if ($in === false) {
            throw new RuntimeException('Cannot open CSV buffer');
        }
        fwrite($in, $csv);
        rewind($in);
        $header = fgetcsv($in, 0, ',', '"', '\\');
        if (!is_array($header) || $header === []) {
            fclose($in);
            throw new RuntimeException('CSV header missing');
        }
        $header = array_map(static fn ($h) => trim((string) $h), $header);
        if (!in_array(self::RECORD_TYPE_LABEL, $header, true) && !in_array('_table', $header, true)) {
            fclose($in);
            throw new RuntimeException('CSV must include a "Record type" column');
        }

        $columns = [];
        foreach ($sheet->fields as $field) {
            $columns[] = [
                'key' => $field->key,
                'label' => $field->label,
                'required' => $field->required,
            ];
        }

        $rows = [];
        while (($cells = fgetcsv($in, 0, ',', '"', '\\')) !== false) {
            if ($cells === [null] || $cells === []) {
                continue;
            }
            $assoc = [];
            foreach ($header as $i => $name) {
                if ($name === '') {
                    continue;
                }
                $assoc[$name] = array_key_exists($i, $cells) ? $cells[$i] : null;
            }
            $typeRaw = trim((string) ($assoc[self::RECORD_TYPE_LABEL] ?? $assoc['_table'] ?? ''));
            if ($typeRaw === '') {
                continue;
            }
            $type = $sheet->recordTypeById($typeRaw);
            if ($type === null) {
                $rows[] = [
                    'record_type' => $typeRaw,
                    'table' => '',
                    'values' => [],
                    'errors' => ['Unknown record type: ' . $typeRaw],
                ];
                continue;
            }
            $values = [];
            $errors = [];
            foreach ($sheet->fields as $field) {
                if ($field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                    continue;
                }
                $raw = $assoc[$field->label] ?? $assoc[$field->key] ?? null;
                if (($raw === null || $raw === '') && $field->required) {
                    $errors[] = $field->label . ' is required';
                }
                if ($raw === null || $raw === '') {
                    continue;
                }
                $values[$field->key] = $this->uncell($raw);
            }
            $rows[] = [
                'record_type' => $type->id,
                'table' => $type->table,
                'values' => $values,
                'errors' => $errors,
            ];
        }
        fclose($in);

        return ['rows' => $rows, 'columns' => $columns];
    }

    /**
     * @param list<array{record_type?: string, table?: string, values?: array<string, mixed>}> $previewRows
     * @return array{
     *   tenant_tables: list<string>,
     *   global_tables: list<string>,
     *   global: array<string, list<array<string, mixed>>>,
     *   tenants: array<string, array<string, list<array<string, mixed>>>>
     * }
     */
    public function previewRowsToTables(array $previewRows, BulkSheet $sheet, string $tenantId): array
    {
        $tenants = [$tenantId => []];
        foreach ($sheet->tables() as $table) {
            $tenants[$tenantId][$table] = [];
        }
        foreach ($previewRows as $entry) {
            $typeId = (string) ($entry['record_type'] ?? '');
            $type = $sheet->recordTypeById($typeId);
            if ($type === null && isset($entry['table'])) {
                $type = $sheet->recordTypeByTable((string) $entry['table']);
            }
            if ($type === null) {
                continue;
            }
            $values = is_array($entry['values'] ?? null) ? $entry['values'] : [];
            $row = [];
            foreach ($sheet->fields as $field) {
                if ($field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                    continue;
                }
                if (!array_key_exists($field->key, $values)) {
                    continue;
                }
                $row[$field->key] = $values[$field->key];
            }
            $tenants[$tenantId][$type->table][] = $row;
        }

        return [
            'tenant_tables' => $sheet->tables(),
            'global_tables' => [],
            'global' => [],
            'tenants' => $tenants,
        ];
    }

    /**
     * Filter a raw tables.json payload to sheet tenant tables only.
     *
     * @param array<string, mixed> $tablesPayload
     * @return array<string, mixed>
     */
    public function filterTenantPayload(array $tablesPayload, BulkSheet $sheet, string $tenantId): array
    {
        $src = is_array($tablesPayload['tenants'][$tenantId] ?? null)
            ? $tablesPayload['tenants'][$tenantId]
            : [];
        // If export returned other tenant keys only, take first matching block.
        if ($src === [] && is_array($tablesPayload['tenants'] ?? null)) {
            foreach ($tablesPayload['tenants'] as $tid => $tables) {
                if ((string) $tid === $tenantId && is_array($tables)) {
                    $src = $tables;
                    break;
                }
            }
            if ($src === []) {
                foreach ($tablesPayload['tenants'] as $tables) {
                    if (is_array($tables)) {
                        $src = $tables;
                        break;
                    }
                }
            }
        }
        $out = [];
        foreach ($sheet->tables() as $table) {
            $list = is_array($src[$table] ?? null) ? $src[$table] : [];
            $filtered = [];
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $slim = [];
                foreach ($sheet->fields as $field) {
                    $type = $sheet->recordTypeByTable($table);
                    if ($type !== null && $field->recordTypes !== [] && !in_array($type->id, $field->recordTypes, true)) {
                        continue;
                    }
                    if (array_key_exists($field->key, $row)) {
                        $slim[$field->key] = $row[$field->key];
                    }
                }
                $filtered[] = $slim;
            }
            $out[$table] = $filtered;
        }

        return [
            'tenant_tables' => $sheet->tables(),
            'global_tables' => [],
            'global' => [],
            'tenants' => [$tenantId => $out],
        ];
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    private function uncell(mixed $raw): mixed
    {
        if ($raw === null) {
            return null;
        }
        $s = (string) $raw;
        if ($s === '') {
            return null;
        }
        $trim = ltrim($s);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            try {
                return json_decode($s, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return $s;
            }
        }

        return $s;
    }
}
