<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class SqlDumpReader
{
    /** @var array<string, list<string>> */
    private array $createCols = [];

    /**
     * Stream INSERT rows for one table. Yields associative rows when a column list is present.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function rows(string $path, string $table): \Generator
    {
        foreach ($this->scan($path, [$table]) as $hit) {
            yield $hit['row'];
        }
    }

    /**
     * One pass over the dump, routing INSERT rows to the named tables.
     *
     * @param list<string> $tables
     * @return \Generator<int, array{table: string, row: array<string, mixed>}>
     */
    public function scan(string $path, array $tables): \Generator
    {
        $want = [];
        foreach ($tables as $name) {
            $want[$name] = true;
        }
        $this->createCols = [];
        $stream = $this->open($path);
        try {
            $buffer = '';
            $i = 0;
            $stmtStart = 0;
            $quote = null;
            $esc = false;
            $block = false;
            $line = false;
            while (true) {
                $chunk = fread($stream, 1 << 16);
                $eof = $chunk === false || $chunk === '';
                if (!$eof) {
                    $buffer .= $chunk;
                }
                $len = strlen($buffer);
                while ($i < $len) {
                    $ch = $buffer[$i];
                    $need = null;
                    if ($line) {
                        if ($ch === "\n") {
                            $line = false;
                        }
                        $i++;
                        continue;
                    }
                    if ($block) {
                        if ($ch === '*' ) {
                            if ($i + 1 >= $len) {
                                $need = 1;
                            } elseif ($buffer[$i + 1] === '/') {
                                $block = false;
                                $i += 2;
                                continue;
                            }
                        }
                        if ($need === null) {
                            $i++;
                            continue;
                        }
                    } elseif ($quote !== null) {
                        if ($esc) {
                            $esc = false;
                            $i++;
                            continue;
                        }
                        if ($ch === '\\') {
                            $esc = true;
                            $i++;
                            continue;
                        }
                        if ($ch === $quote) {
                            if ($i + 1 >= $len) {
                                $need = 1;
                            } elseif ($buffer[$i + 1] === $quote) {
                                $i += 2;
                                continue;
                            } else {
                                $quote = null;
                                $i++;
                                continue;
                            }
                        } else {
                            $i++;
                            continue;
                        }
                    } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                        $quote = $ch;
                        $i++;
                        continue;
                    } elseif ($ch === '#') {
                        $line = true;
                        $i++;
                        continue;
                    } elseif ($ch === '-') {
                        if ($i + 1 >= $len) {
                            $need = 1;
                        } elseif ($buffer[$i + 1] === '-') {
                            $line = true;
                            $i += 2;
                            continue;
                        }
                    } elseif ($ch === '/') {
                        if ($i + 1 >= $len) {
                            $need = 1;
                        } elseif ($buffer[$i + 1] === '*') {
                            $block = true;
                            $i += 2;
                            continue;
                        }
                    } elseif ($ch === ';') {
                        $stmt = substr($buffer, $stmtStart, $i - $stmtStart);
                        $this->rememberCreate($stmt);
                        foreach ($this->parseInsert($stmt, $want) as $hit) {
                            yield $hit;
                        }
                        $i++;
                        $stmtStart = $i;
                        continue;
                    }
                    if ($need !== null) {
                        break;
                    }
                    $i++;
                }
                if ($stmtStart > 0) {
                    $buffer = substr($buffer, $stmtStart);
                    $i -= $stmtStart;
                    $stmtStart = 0;
                }
                if ($eof) {
                    break;
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return resource
     */
    private function open(string $path)
    {
        if (str_ends_with(strtolower($path), '.gz')) {
            $fh = fopen('compress.zlib://' . $path, 'rb');
        } else {
            $fh = fopen($path, 'rb');
        }
        if ($fh === false) {
            throw new \RuntimeException('sql_unreadable');
        }

        return $fh;
    }

    /**
     * @param array<string, true> $want
     * @return list<array{table: string, row: array<string, mixed>}>
     */
    private function parseInsert(string $stmt, array $want): array
    {
        $stmt = $this->stripLeadingComments($stmt);
        if (!preg_match('/^INSERT\s+/i', $stmt)) {
            return [];
        }
        if (preg_match('/^INSERT\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*INTO\s+/i', $stmt, $m) !== 1) {
            return [];
        }
        $rest = substr($stmt, strlen($m[0]));
        $table = $this->readIdent($rest);
        if ($table === null || !isset($want[$table])) {
            return [];
        }
        $cols = null;
        $rest = ltrim($rest);
        if (str_starts_with($rest, '(')) {
            $close = $this->matchingParen($rest, 0);
            if ($close === null) {
                return [];
            }
            $inner = substr($rest, 1, $close - 1);
            $cols = [];
            foreach (explode(',', $inner) as $c) {
                $cols[] = trim($c, " \t\n\r`'\"`");
            }
            $rest = ltrim(substr($rest, $close + 1));
        }
        if ($cols === null) {
            $cols = $this->createCols[$table] ?? null;
        }
        if (!preg_match('/^VALUES\s*/i', $rest, $vm)) {
            return [];
        }
        $tuples = substr($rest, strlen($vm[0]));
        $out = [];
        foreach ($this->splitTuples($tuples) as $tuple) {
            $fields = $this->splitFields($tuple);
            if ($cols !== null && count($cols) === count($fields)) {
                $row = array_combine($cols, $fields) ?: [];
            } else {
                $row = [];
                foreach ($fields as $i => $v) {
                    $row['c' . $i] = $v;
                }
            }
            $out[] = ['table' => $table, 'row' => $row];
        }

        return $out;
    }

    private function rememberCreate(string $stmt): void
    {
        $sql = $this->stripLeadingComments($stmt);
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?/i', $sql, $m) !== 1) {
            return;
        }
        $sql = substr($sql, strlen($m[0]));
        $table = $this->readIdent($sql);
        if ($table === null) {
            return;
        }
        $sql = ltrim($sql);
        if (!str_starts_with($sql, '(')) {
            return;
        }
        $close = $this->matchingParen($sql, 0);
        if ($close === null) {
            return;
        }
        $cols = [];
        foreach ($this->splitCreateColumns(substr($sql, 1, $close - 1)) as $def) {
            $def = ltrim($def);
            if ($def === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $def) === 1) {
                continue;
            }
            $name = $this->readIdent($def);
            if ($name !== null) {
                $cols[] = $name;
            }
        }
        if ($cols !== []) {
            $this->createCols[$table] = $cols;
        }
    }

    /**
     * @return list<string>
     */
    private function splitCreateColumns(string $inner): array
    {
        $out = [];
        $buf = '';
        $len = strlen($inner);
        $depth = 0;
        $quote = null;
        $esc = false;
        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];
            if ($quote !== null) {
                $buf .= $ch;
                if ($esc) {
                    $esc = false;
                    continue;
                }
                if ($ch === '\\') {
                    $esc = true;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buf .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);
                $buf .= $ch;
                continue;
            }
            if ($ch === ',' && $depth === 0) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $out[] = $buf;
        }

        return $out;
    }

    private function stripLeadingComments(string $sql): string
    {
        while (true) {
            $sql = ltrim($sql);
            if (str_starts_with($sql, '--') || str_starts_with($sql, '#')) {
                $nl = strpos($sql, "\n");
                $sql = $nl === false ? '' : substr($sql, $nl + 1);
                continue;
            }
            if (str_starts_with($sql, '/*')) {
                $end = strpos($sql, '*/');
                $sql = $end === false ? '' : substr($sql, $end + 2);
                continue;
            }
            break;
        }

        return ltrim($sql);
    }

    private function readIdent(string &$sql): ?string
    {
        $sql = ltrim($sql);
        if ($sql === '') {
            return null;
        }
        if ($sql[0] === '`' || $sql[0] === '"' || $sql[0] === "'") {
            $q = $sql[0];
            $end = strpos($sql, $q, 1);
            if ($end === false) {
                return null;
            }
            $name = substr($sql, 1, $end - 1);
            $sql = substr($sql, $end + 1);

            return $name;
        }
        if (preg_match('/^([A-Za-z0-9_]+)/', $sql, $m) !== 1) {
            return null;
        }
        $sql = substr($sql, strlen($m[1]));

        return $m[1];
    }

    private function matchingParen(string $sql, int $open): ?int
    {
        $len = strlen($sql);
        $depth = 0;
        $quote = null;
        $esc = false;
        for ($i = $open; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== null) {
                if ($esc) {
                    $esc = false;
                    continue;
                }
                if ($ch === '\\') {
                    $esc = true;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function splitTuples(string $sql): array
    {
        $tuples = [];
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && $sql[$i] !== '(') {
                if ($sql[$i] === ';') {
                    return $tuples;
                }
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $close = $this->matchingParen($sql, $i);
            if ($close === null) {
                break;
            }
            $tuples[] = substr($sql, $i + 1, $close - $i - 1);
            $i = $close + 1;
        }

        return $tuples;
    }

    /** @return list<mixed> */
    private function splitFields(string $tuple): array
    {
        $fields = [];
        $len = strlen($tuple);
        $i = 0;
        while ($i <= $len) {
            while ($i < $len && ($tuple[$i] === ' ' || $tuple[$i] === "\t" || $tuple[$i] === "\n" || $tuple[$i] === "\r")) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            [$value, $i] = $this->readField($tuple, $i, $len);
            $fields[] = $value;
            while ($i < $len && ($tuple[$i] === ' ' || $tuple[$i] === "\t")) {
                $i++;
            }
            if ($i < $len && $tuple[$i] === ',') {
                $i++;
            }
        }

        return $fields;
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private function readField(string $sql, int $i, int $len): array
    {
        if ($i >= $len) {
            return [null, $i];
        }
        $ch = $sql[$i];
        if ($ch === "'" || $ch === '"') {
            [$raw, $next] = $this->readQuoted($sql, $i, $len, $ch);

            return [$raw, $next];
        }
        $buf = '';
        while ($i < $len && $sql[$i] !== ',') {
            $buf .= $sql[$i];
            $i++;
        }
        $raw = trim($buf);
        if (strcasecmp($raw, 'NULL') === 0) {
            return [null, $i];
        }
        if (str_starts_with($raw, '0x') && preg_match('/^0x[0-9a-fA-F]+$/', $raw) === 1) {
            $bin = hex2bin(substr($raw, 2));

            return [$bin === false ? '' : $bin, $i];
        }

        return [$raw, $i];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readQuoted(string $sql, int $i, int $len, string $quote): array
    {
        $i++;
        $out = '';
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $out .= $this->decodeEscape($sql[$i + 1]);
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $out .= $quote;
                    $i += 2;
                    continue;
                }

                return [$out, $i + 1];
            }
            $out .= $ch;
            $i++;
        }

        return [$out, $i];
    }

    private function decodeEscape(string $ch): string
    {
        return match ($ch) {
            '0' => "\0",
            "'" => "'",
            '"' => '"',
            'b' => "\x08",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'Z' => "\x1a",
            '\\' => '\\',
            '%' => '%',
            '_' => '_',
            default => $ch,
        };
    }
}
