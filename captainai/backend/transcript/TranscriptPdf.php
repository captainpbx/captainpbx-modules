<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcript;

/**
 * One-page-or-more transcript PDF: summary, caller, callee, then each line.
 */
final class TranscriptPdf
{
    /** @param array<string, mixed> $detail */
    public function render(array $detail): string
    {
        $pages = $this->paginate($this->blocks($detail));
        $fontRegular = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $fontBold = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects = ['', '', $fontRegular, $fontBold];
        $pageIds = [];
        foreach ($pages as $commands) {
            $stream = implode("\n", $commands) . "\n";
            $objects[] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
            $contentId = count($objects);
            $pageIds[] = count($objects) + 1;
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents ' . $contentId . ' 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> >>';
        }
        if ($pageIds === []) {
            $pageIds[] = 5;
            $objects[] = "<< /Length 0 >>\nstream\nendstream";
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 5 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> >>';
        }
        $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds));
        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Count ' . count($pageIds) . ' /Kids [' . $kids . '] >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

        return $pdf;
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<array{font: string, size: int, text: string}>
     */
    private function blocks(array $detail): array
    {
        $conv = is_array($detail['conversation'] ?? null) ? $detail['conversation'] : [];
        $kind = (string) ($conv['kind'] ?? 'call') === 'voicemail' ? 'Voicemail' : 'Call';
        $when = $this->when((string) ($conv['created_at'] ?? ''));
        $minutes = number_format(((int) ($conv['usage_seconds'] ?? 0)) / 60, 1);
        $sentiment = trim((string) ($conv['sentiment_overall'] ?? ''));
        if ($sentiment === '') {
            $sentiment = 'unknown';
        }
        $caller = $this->partyLine($conv['party_a'] ?? null);
        $otherRole = $kind === 'Voicemail' ? 'Mailbox' : 'Callee';
        $other = $this->partyLine($conv['party_b'] ?? null);
        $spoken = trim((string) ($detail['summary'] ?? ''));
        $facts = $kind . ' on ' . $when . '. Duration ' . $minutes . ' minutes. Sentiment: ' . $sentiment . '.';
        $blocks = [
            ['font' => 'F2', 'size' => 18, 'text' => $kind . ' transcript'],
            ['font' => 'F2', 'size' => 13, 'text' => 'Summary'],
            ['font' => 'F1', 'size' => 11, 'text' => $spoken !== '' ? $spoken : $facts],
        ];
        if ($spoken !== '') {
            $blocks[] = ['font' => 'F1', 'size' => 11, 'text' => $facts];
        }
        $blocks = array_merge($blocks, [
            ['font' => 'F2', 'size' => 13, 'text' => 'Caller'],
            ['font' => 'F1', 'size' => 11, 'text' => $caller !== '' ? $caller : 'Unknown'],
            ['font' => 'F2', 'size' => 13, 'text' => $otherRole],
            ['font' => 'F1', 'size' => 11, 'text' => $other !== '' ? $other : 'Unknown'],
            ['font' => 'F2', 'size' => 13, 'text' => 'Transcript'],
        ]);
        $utterances = is_array($detail['utterances'] ?? null) ? $detail['utterances'] : [];
        $wrote = false;
        foreach ($utterances as $line) {
            if (!is_array($line)) {
                continue;
            }
            $text = trim((string) ($line['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $role = (string) ($line['role'] ?? '');
            $who = match ($role) {
                'mailbox' => 'Mailbox',
                'callee' => 'Callee',
                default => 'Caller',
            };
            $label = trim((string) ($line['label'] ?? ''));
            $head = $this->clock((float) ($line['start'] ?? 0)) . '  ' . $who;
            if ($label !== '') {
                $head .= '  ' . $label;
            }
            $blocks[] = ['font' => 'F2', 'size' => 11, 'text' => $head];
            $blocks[] = ['font' => 'F1', 'size' => 11, 'text' => $text];
            $wrote = true;
        }
        if (!$wrote) {
            $fallback = trim((string) ($detail['transcript'] ?? ''));
            $blocks[] = ['font' => 'F1', 'size' => 11, 'text' => $fallback !== '' ? $fallback : 'No transcript.'];
        }

        return $blocks;
    }

    /**
     * @param list<array{font: string, size: int, text: string}> $blocks
     * @return list<list<string>>
     */
    private function paginate(array $blocks): array
    {
        $pages = [];
        $commands = ['BT'];
        $y = 800;
        $open = true;
        foreach ($blocks as $block) {
            $wrapped = $this->wrap($block['text'], $block['size'] >= 16 ? 48 : 90);
            if ($wrapped === []) {
                $wrapped = [''];
            }
            foreach ($wrapped as $line) {
                $leading = $block['size'] + ($block['size'] >= 16 ? 10 : 6);
                if ($y - $leading < 48) {
                    $commands[] = 'ET';
                    $pages[] = $commands;
                    $commands = ['BT'];
                    $y = 800;
                    $open = true;
                }
                $commands[] = '/' . $block['font'] . ' ' . $block['size'] . ' Tf';
                $commands[] = '1 0 0 1 48 ' . $y . ' Tm';
                $commands[] = '(' . $this->encode($line) . ') Tj';
                $y -= $leading;
            }
            $y -= 4;
        }
        if ($open) {
            $commands[] = 'ET';
            $pages[] = $commands;
        }

        return $pages;
    }

    /** @return list<string> */
    private function wrap(string $text, int $width): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            $paragraph = trim(preg_replace('/[ \t]+/u', ' ', $paragraph) ?? $paragraph);
            if ($paragraph === '') {
                $lines[] = '';
                continue;
            }
            while (mb_strlen($paragraph) > $width) {
                $slice = mb_substr($paragraph, 0, $width);
                $cut = mb_strrpos($slice, ' ');
                if ($cut === false || $cut < 12) {
                    $cut = $width;
                }
                $lines[] = rtrim(mb_substr($paragraph, 0, $cut));
                $paragraph = ltrim(mb_substr($paragraph, $cut));
            }
            $lines[] = $paragraph;
        }

        return $lines;
    }

    private function encode(string $text): string
    {
        $out = '';
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $char) {
            $byte = mb_convert_encoding($char, 'Windows-1252', 'UTF-8');
            if (!is_string($byte) || strlen($byte) !== 1) {
                $out .= '?';
                continue;
            }
            $ord = ord($byte);
            if ($ord === 92 || $ord === 40 || $ord === 41) {
                $out .= '\\' . $byte;
                continue;
            }
            if ($ord < 32) {
                $out .= ' ';
                continue;
            }
            $out .= $byte;
        }

        return $out;
    }

    private function when(string $raw): string
    {
        if ($raw === '') {
            return 'unknown time';
        }
        try {
            return (new \DateTimeImmutable($raw))->format('j M Y, g:i A T');
        } catch (\Throwable) {
            return $raw;
        }
    }

    private function clock(float $seconds): string
    {
        $whole = max(0, (int) floor($seconds));

        return sprintf('%d:%02d', intdiv($whole, 60), $whole % 60);
    }

    private function partyLine(mixed $party): string
    {
        if (!is_array($party)) {
            return '';
        }
        $name = trim((string) ($party['name'] ?? ''));
        $number = trim((string) ($party['number'] ?? ''));
        if ($name !== '' && $number !== '' && $name !== $number && !str_ends_with($name, $number)) {
            return $name . ' · ' . $number;
        }

        return $name !== '' ? $name : $number;
    }
}
