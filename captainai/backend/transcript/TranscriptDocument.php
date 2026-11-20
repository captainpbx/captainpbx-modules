<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcript;

final class TranscriptDocument
{
    public const VERSION = '0.0.2';

    /**
     * @param array<string, mixed> $meta
     * @param list<array{speaker: string, start: float, end: float, text: string, sentiment?: string|null, party?: string|int|null}> $utterances
     * @return array<string, mixed>
     */
    public function build(array $meta, array $utterances, ?string $audioLocator = null): array
    {
        $uuid = (string) ($meta['uuid'] ?? $this->uuid());
        $now = gmdate('c');
        $parties = [
            ['tel' => $meta['src'] ?? null, 'name' => $meta['src_name'] ?? null, 'role' => 'caller'],
            [
                'tel' => $meta['dst'] ?? null,
                'name' => $meta['dst_name'] ?? null,
                'role' => (($meta['kind'] ?? '') === 'voicemail') ? 'mailbox' : 'agent',
            ],
        ];
        $speakerIndex = [];
        $dialog = [];
        foreach ($utterances as $u) {
            $spk = (string) ($u['speaker'] ?? 'A');
            $party = $this->explicitParty($u);
            if ($party === null) {
                if (!isset($speakerIndex[$spk])) {
                    $speakerIndex[$spk] = count($speakerIndex) % 2;
                }
                $party = $speakerIndex[$spk];
            }
            $start = (float) ($u['start'] ?? 0);
            $end = (float) ($u['end'] ?? $start);
            $entry = [
                'type' => 'text',
                'start' => $start,
                'duration' => max(0, $end - $start),
                'party' => $party,
                'body' => (string) ($u['text'] ?? ''),
            ];
            if (!empty($u['sentiment'])) {
                $entry['captainai_sentiment'] = $u['sentiment'];
            }
            if (isset($u['sentiment_score']) && is_numeric($u['sentiment_score'])) {
                $entry['captainai_sentiment_score'] = (float) $u['sentiment_score'];
            }
            $dialog[] = $entry;
        }
        $analysis = [
            [
                'type' => 'transcript',
                'vendor' => (string) ($meta['provider'] ?? 'deepgram'),
                'body' => ['utterances' => $utterances],
            ],
        ];
        $summary = trim((string) ($meta['summary'] ?? ''));
        if ($summary !== '') {
            $analysis[] = [
                'type' => 'summary',
                'vendor' => (string) ($meta['provider'] ?? 'deepgram'),
                'body' => ['short' => $summary],
            ];
        }
        if (!empty($meta['sentiment_overall'])) {
            array_unshift($analysis, [
                'type' => 'sentiment',
                'vendor' => 'captainai',
                'body' => ['overall' => $meta['sentiment_overall']],
            ]);
        }
        $doc = [
            'format' => 'transcript',
            'format_version' => self::VERSION,
            'uuid' => $uuid,
            'created_at' => $now,
            'updated_at' => $now,
            'parties' => $parties,
            'dialog' => $dialog,
            'analysis' => $analysis,
            'attachments' => [],
            'metadata' => [
                'captainai' => [
                    'kind' => $meta['kind'] ?? 'call',
                    'source_type' => $meta['source_type'] ?? null,
                    'source_id' => $meta['source_id'] ?? null,
                    'linkedid' => $meta['linkedid'] ?? null,
                    'owner_user_id' => $meta['owner_user_id'] ?? null,
                    'tenant_id' => $meta['tenant_id'] ?? null,
                ],
            ],
        ];
        if ($audioLocator !== null && $audioLocator !== '') {
            $doc['attachments'][] = [
                'type' => 'recording',
                'body' => basename($audioLocator),
                'captainai_locator' => $audioLocator,
            ];
        }

        return $this->ensureTranscript($doc);
    }

    /**
     * Fill empty party name/number from the call or voicemail record.
     *
     * @param array<string, mixed> $doc
     * @param array{a?: array{number?: string, name?: string}, b?: array{number?: string, name?: string}} $resolved
     * @return array<string, mixed>
     */
    public function overlayParties(array $doc, array $resolved): array
    {
        $existing = is_array($doc['parties'] ?? null) ? array_values($doc['parties']) : [];
        $kind = '';
        $meta = $doc['metadata']['captainai'] ?? null;
        if (is_array($meta)) {
            $kind = (string) ($meta['kind'] ?? '');
        }
        $doc['parties'] = [
            $this->mergeParty($existing[0] ?? null, $resolved['a'] ?? [], 'caller'),
            $this->mergeParty($existing[1] ?? null, $resolved['b'] ?? [], $kind === 'voicemail' ? 'mailbox' : 'agent'),
        ];

        return $doc;
    }

    /**
     * @param array{number?: string, name?: string} $resolved
     * @return array{tel: string|null, name: string|null, role: string}
     */
    private function mergeParty(mixed $existing, array $resolved, string $role): array
    {
        $tel = is_array($existing) ? trim((string) ($existing['tel'] ?? '')) : '';
        $name = is_array($existing) ? trim((string) ($existing['name'] ?? '')) : '';
        if ($tel === '') {
            $tel = trim((string) ($resolved['number'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($resolved['name'] ?? ''));
        }
        $kept = is_array($existing) ? trim((string) ($existing['role'] ?? '')) : '';

        return [
            'tel' => $tel !== '' ? $tel : null,
            'name' => $name !== '' ? $name : null,
            'role' => $kept !== '' ? $kept : $role,
        ];
    }

    /**
     * One full transcript string, plus timed lines for playback.
     * Older files only stored dialog lines; this fills `transcript` from every line.
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    public function ensureTranscript(array $doc): array
    {
        unset($doc['vcon']);
        if (!isset($doc['format'])) {
            $doc['format'] = 'transcript';
            $doc['format_version'] = self::VERSION;
        }
        $lines = [];
        $utterances = [];
        $parties = is_array($doc['parties'] ?? null) ? array_values($doc['parties']) : [];
        $dialog = is_array($doc['dialog'] ?? null) ? $doc['dialog'] : [];
        foreach ($dialog as $d) {
            if (!is_array($d)) {
                continue;
            }
            $body = trim((string) ($d['body'] ?? ''));
            if ($body === '') {
                continue;
            }
            $idx = (int) ($d['party'] ?? 0);
            $side = $idx === 0 ? 'a' : 'b';
            $role = $this->roleFor($parties[$idx] ?? null, $side);
            $who = $this->partyLabel($parties[$idx] ?? null);
            $roleWord = match ($role) {
                'mailbox' => 'Mailbox',
                'callee' => 'Callee',
                default => 'Caller',
            };
            $shown = $who !== '' ? $roleWord . ' · ' . $who : $roleWord;
            $start = (float) ($d['start'] ?? 0);
            $duration = (float) ($d['duration'] ?? 0);
            $lines[] = $shown . ': ' . $body;
            $utterances[] = [
                'start' => $start,
                'end' => $start + max(0, $duration),
                'text' => $body,
                'sentiment' => isset($d['captainai_sentiment']) ? (string) $d['captainai_sentiment'] : null,
                'party' => $side,
                'role' => $role,
                'label' => $who,
            ];
        }
        $text = implode("\n", $lines);
        $doc['transcript'] = $text;
        $analysis = is_array($doc['analysis'] ?? null) ? $doc['analysis'] : [];
        $found = false;
        foreach ($analysis as $i => $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'transcript') {
                continue;
            }
            $body = is_array($item['body'] ?? null) ? $item['body'] : [];
            $body['text'] = $text;
            $analysis[$i]['body'] = $body;
            $found = true;
            break;
        }
        if (!$found && $text !== '') {
            $analysis[] = [
                'type' => 'transcript',
                'vendor' => 'captainai',
                'body' => ['text' => $text],
            ];
        }
        $doc['analysis'] = $analysis;
        $doc['utterances'] = $utterances;
        $doc['summary'] = $this->summaryText($analysis);

        return $doc;
    }

    /** @param list<mixed> $analysis */
    private function summaryText(array $analysis): string
    {
        foreach ($analysis as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'summary') {
                continue;
            }
            $body = $item['body'] ?? null;
            if (!is_array($body)) {
                continue;
            }
            $short = trim((string) ($body['short'] ?? $body['text'] ?? ''));
            if ($short !== '') {
                return $short;
            }
        }

        return '';
    }

    /** @param array<string, mixed> $utterance */
    private function explicitParty(array $utterance): ?int
    {
        if (!array_key_exists('party', $utterance) || $utterance['party'] === null || $utterance['party'] === '') {
            return null;
        }
        $party = $utterance['party'];
        if ($party === 'a' || $party === 'caller' || $party === 0 || $party === '0') {
            return 0;
        }
        if ($party === 'b' || $party === 'callee' || $party === 1 || $party === '1') {
            return 1;
        }

        return null;
    }

    private function roleFor(mixed $party, string $side): string
    {
        $role = is_array($party) ? (string) ($party['role'] ?? '') : '';
        if ($role === 'mailbox') {
            return 'mailbox';
        }
        if ($role === 'agent' || $role === 'callee' || $side === 'b') {
            return 'callee';
        }

        return 'caller';
    }

    private function partyLabel(mixed $party): string
    {
        if (!is_array($party)) {
            return '';
        }
        $name = trim((string) ($party['name'] ?? ''));
        $tel = trim((string) ($party['tel'] ?? ''));
        if ($name !== '' && $tel !== '' && strcasecmp($name, $tel) !== 0) {
            return $name . ' ' . $tel;
        }

        return $name !== '' ? $name : $tel;
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
