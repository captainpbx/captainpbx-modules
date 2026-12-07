<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Source;

final class VoicemailConfReader
{
    /**
     * @return array{general: array<string, string>, mailboxes: list<array<string, mixed>>}
     */
    public function read(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return ['general' => [], 'mailboxes' => []];
        }

        return $this->parse($raw);
    }

    /**
     * @return array{general: array<string, string>, mailboxes: list<array<string, mixed>>}
     */
    public function parse(string $raw): array
    {
        $general = [];
        $mailboxes = [];
        $section = '';
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, ';') || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $m) === 1) {
                $section = $m[1];
                continue;
            }
            if ($section === 'general' && str_contains($line, '=')) {
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                $general[$k] = $v;
                continue;
            }
            if (preg_match('/^(\d+)\s*=>\s*(.*)$/', $line, $m) === 1) {
                $parts = explode(',', $m[2]);
                $opts = [];
                $optStr = $parts[4] ?? '';
                foreach (explode('|', $optStr) as $pair) {
                    if (str_contains($pair, '=')) {
                        [$ok, $ov] = explode('=', $pair, 2);
                        $opts[trim($ok)] = trim($ov);
                    }
                }
                $mailboxes[] = [
                    'mailbox' => $m[1],
                    'context' => $section !== '' ? $section : 'default',
                    'pin' => $parts[0] ?? '',
                    'name' => $parts[1] ?? '',
                    'email' => $parts[2] ?? '',
                    'pager' => $parts[3] ?? '',
                    'options' => $opts,
                ];
            }
        }

        return ['general' => $general, 'mailboxes' => $mailboxes];
    }
}
