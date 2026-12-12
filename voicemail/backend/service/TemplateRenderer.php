<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

/** Renders {{var}} placeholders; unknown vars become empty. */
final class TemplateRenderer
{
    /**
     * @return list<array{key: string, label: string, example: string}>
     */
    public static function catalog(): array
    {
        return [
            ['key' => 'organization', 'label' => 'Organization', 'example' => 'Acme'],
            ['key' => 'user_name', 'label' => 'User name', 'example' => 'Pat Lee'],
            ['key' => 'extension', 'label' => 'Extension number', 'example' => '100'],
            ['key' => 'extension_name', 'label' => 'Extension name', 'example' => 'Front desk'],
            ['key' => 'mailbox', 'label' => 'Mailbox id', 'example' => '100@vm-acme'],
            ['key' => 'caller_id', 'label' => 'Caller ID', 'example' => '+15551212'],
            ['key' => 'caller_name', 'label' => 'Caller name', 'example' => 'Alice'],
            ['key' => 'cid_num', 'label' => 'Caller number alias', 'example' => '+15551212'],
            ['key' => 'cid_name', 'label' => 'Caller name alias', 'example' => 'Alice'],
            ['key' => 'duration', 'label' => 'Duration', 'example' => '0:42'],
            ['key' => 'duration_seconds', 'label' => 'Duration seconds', 'example' => '42'],
            ['key' => 'received_at', 'label' => 'Received (local)', 'example' => '2026-09-04 12:01'],
            ['key' => 'received_at_iso', 'label' => 'Received ISO', 'example' => '2026-09-04T06:31:00Z'],
            ['key' => 'message_id', 'label' => 'Message id', 'example' => '01H…'],
            ['key' => 'folder', 'label' => 'Folder', 'example' => 'inbox'],
            [
                'key' => 'transcript',
                'label' => 'Transcription',
                'example' => "Transcription\n\nSentiment: neutral\n\nSummary:\n(Caller asked about office hours.)\n\nFull transcription:\nHi, calling about hours…",
            ],
            ['key' => 'system_name', 'label' => 'Product name', 'example' => 'CaptainPBX'],
        ];
    }

    /**
     * Remove play-URL CTAs and obsolete transcript vars from stored templates.
     */
    public static function sanitizeTemplateBody(string $body): string
    {
        $body = preg_replace('/Listen to message\s*/iu', '', $body) ?? $body;
        $body = preg_replace('/If the button does not work,?\s*open:\s*/iu', '', $body) ?? $body;
        $body = preg_replace('/\{\{\s*play_url\s*\}\}/i', '', $body) ?? $body;
        $body = preg_replace('/\{\{\s*mediavault_url\s*\}\}/i', '', $body) ?? $body;
        $body = preg_replace('/\{\{\s*transcript_status\s*\}\}/i', '', $body) ?? $body;
        if (preg_match('/\{\{\s*transcript_excerpt\s*\}\}/i', $body) === 1) {
            if (preg_match('/\{\{\s*transcript\s*\}\}/i', $body) === 1) {
                $body = preg_replace('/\{\{\s*transcript_excerpt\s*\}\}/i', '', $body) ?? $body;
            } else {
                $body = preg_replace('/\{\{\s*transcript_excerpt\s*\}\}/i', '{{transcript}}', $body) ?? $body;
            }
        }
        // Collapse excess blank lines left by removals.
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;

        return trim($body) . (trim($body) !== '' ? "\n" : '');
    }

    /**
     * Build the single Transcription email block (sentiment + summary + full text).
     *
     * @param array{
     *   status?: string,
     *   text?: string|null,
     *   sentiment_overall?: string|null,
     *   summary?: string|null
     * }|null $lookup
     */
    public static function formatTranscriptBlock(?array $lookup): string
    {
        if ($lookup === null) {
            return '';
        }
        $status = strtolower(trim((string) ($lookup['status'] ?? '')));
        $text = trim((string) ($lookup['text'] ?? ''));
        $sentiment = trim((string) ($lookup['sentiment_overall'] ?? ''));
        $summary = trim((string) ($lookup['summary'] ?? ''));

        if ($text === '' && $sentiment === '' && $summary === '') {
            if (in_array($status, ['pending', 'queued', 'processing', 'running'], true)) {
                return "Transcription\n\n(Processing — not ready yet.)\n";
            }

            return '';
        }

        $lines = ['Transcription', ''];
        // Not every vendor or language gives a summary or sentiment; leave the line out instead of a dash.
        if ($sentiment !== '') {
            $lines[] = 'Sentiment: ' . $sentiment;
            $lines[] = '';
        }
        if ($summary !== '') {
            $lines[] = 'Summary:';
            $lines[] = $summary;
            $lines[] = '';
        }
        $lines[] = 'Full transcription:';
        $lines[] = $text !== '' ? $text : '—';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, scalar|null> $vars
     */
    public function render(string $template, array $vars): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($vars): string {
                $key = strtolower($m[1]);
                if (!array_key_exists($key, $vars) || $vars[$key] === null) {
                    return '';
                }

                return (string) $vars[$key];
            },
            $template,
        );
    }
}
