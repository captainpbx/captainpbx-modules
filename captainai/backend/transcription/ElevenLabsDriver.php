<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcription;

final class ElevenLabsDriver implements AiSttDriver
{
    /** A pause longer than this starts a new line, close to the vendor default elsewhere. */
    private const GAP_SECONDS = 0.8;

    private const EDIT = 'Return JSON only, no other text, in this shape: {"summary": "one short paragraph about the recording",'
        . ' "sentences": [{"text": "one sentence copied exactly from the transcript", "sentiment": "positive or negative or neutral"}]}.'
        . ' Cover every sentence of the transcript in order.';

    public function __construct(
        private readonly string $apiKey,
    ) {
    }

    public function id(): string
    {
        return 'elevenlabs';
    }

    public function transcribe(string $audioPath, array $options): array
    {
        if ($this->apiKey === '' || !is_file($audioPath)) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => 0, 'error' => 'Missing API key or audio'];
        }
        $multichannel = !empty($options['multichannel']);
        $wavSeconds = self::wavSeconds($audioPath);
        $usageSeconds = $wavSeconds ?? max(1, (int) round(((int) filesize($audioPath) - 44) / 16000));

        $fields = $this->buildFields($options);
        $fields['file'] = new \CURLFile($audioPath, 'audio/wav', basename($audioPath));

        $ch = curl_init('https://api.elevenlabs.io/v1/speech-to-text');
        if ($ch === false) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => $usageSeconds, 'error' => 'curl init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['xi-api-key: ' . $this->apiKey, 'Accept: application/json'],
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Long recordings take longer here than with the other vendor.
            CURLOPT_TIMEOUT => 300,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sent = (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD) > 0;
        $err = curl_error($ch);
        curl_close($ch);
        if (!is_string($resp) || $code < 200 || $code >= 300) {
            return [
                'success' => false,
                'utterances' => [],
                'usage_seconds' => $usageSeconds,
                // A request that was sent but never answered may still be charged.
                'maybe_billed' => ($code === 0 && $sent) || ($code >= 200 && $code < 300),
                'error' => $err !== '' ? $err : ('ElevenLabs HTTP ' . $code . ' ' . (is_string($resp) ? substr($resp, 0, 200) : '')),
            ];
        }
        try {
            /** @var array<string, mixed> $json */
            $json = json_decode($resp, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => $usageSeconds, 'maybe_billed' => true, 'error' => $e->getMessage()];
        }

        return $this->result($json, $multichannel, !empty($options['sentiment']), $wavSeconds);
    }

    /** ok, no_access or error, for the platform "test key" button. */
    public function checkKey(): string
    {
        $ch = curl_init('https://api.elevenlabs.io/v1/user');
        if ($ch === false) {
            return 'error';
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['xi-api-key: ' . $this->apiKey, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return self::keyStatus($code, is_string($body) ? $body : '');
    }

    /** A key limited to some endpoints is refused here with missing_permissions but still works for transcription. */
    public static function keyStatus(int $code, string $body): string
    {
        if ($code === 200 || ($code === 401 && str_contains($body, 'missing_permissions'))) {
            return 'ok';
        }

        return in_array($code, [401, 403], true) ? 'no_access' : 'error';
    }

    /**
     * Form fields of one request, without the file.
     *
     * @param array{model?: string, language?: string, diarize?: bool, multichannel?: bool, sentiment?: bool} $options
     * @return array<string, string>
     */
    public function buildFields(array $options): array
    {
        $multichannel = !empty($options['multichannel']);
        $fields = [
            'model_id' => (string) ($options['model'] ?? '') ?: 'scribe_v2',
            'timestamps_granularity' => 'word',
            'tag_audio_events' => 'false',
        ];
        $language = self::languageCode((string) ($options['language'] ?? ''));
        if ($language !== '') {
            $fields['language_code'] = $language;
        }
        if ($multichannel) {
            $fields['use_multi_channel'] = 'true';
            $fields['multichannel_output_style'] = 'combined';
        } else {
            $fields['diarize'] = !empty($options['diarize']) ? 'true' : 'false';
            // The summary and line sentiment come back as an edit of the transcript. Not allowed on stereo files.
            $fields['transcript_edit'] = self::EDIT;
        }

        return $fields;
    }

    /** Scribe takes ISO 639 codes: pt-BR becomes pt. */
    public static function languageCode(string $language): string
    {
        $primary = strtolower(trim(explode('-', str_replace('_', '-', trim($language)))[0]));

        return preg_match('/^[a-z]{2,3}$/', $primary) === 1 ? $primary : '';
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    public function result(array $json, bool $multichannel, bool $sentiment, ?int $wavSeconds): array
    {
        $usageSeconds = $this->usageSeconds($json, $wavSeconds, $multichannel);
        $utterances = $this->mapUtterances($json);
        if ($utterances === []) {
            foreach (self::chunks($json) as $i => $chunk) {
                $text = trim((string) ($chunk['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $row = ['speaker' => 'A', 'start' => 0.0, 'end' => (float) $usageSeconds, 'text' => $text, 'sentiment' => null];
                if ($multichannel) {
                    $channel = is_numeric($chunk['channel_index'] ?? null) ? (int) $chunk['channel_index'] : (int) $i;
                    $row['party'] = $channel === 0 ? 'a' : 'b';
                    $row['speaker'] = $channel === 0 ? 'caller' : 'callee';
                }
                $utterances[] = $row;
            }
        }
        $edit = $this->parseEdit($json);
        if ($sentiment) {
            $utterances = $this->applySentences($utterances, $edit['sentences']);
        }
        $requestId = $json['transcription_id'] ?? null;

        return [
            'success' => true,
            'utterances' => $utterances,
            'usage_seconds' => $usageSeconds,
            'request_id' => is_string($requestId) && $requestId !== '' ? $requestId : null,
            'sentiment_overall' => $this->overallFromUtterances($utterances),
            'summary' => $edit['summary'],
            'raw' => $json,
        ];
    }

    /**
     * Words grouped into lines. Channel 0 is the caller and channel 1 the callee; without channels the
     * speaker label is kept the same way diarized lines are.
     *
     * @param array<string, mixed> $json
     * @return list<array{speaker: string, start: float, end: float, text: string, sentiment: string|null, party?: string}>
     */
    public function mapUtterances(array $json): array
    {
        $words = [];
        foreach (self::chunks($json) as $i => $chunk) {
            $chunkChannel = is_numeric($chunk['channel_index'] ?? null) ? (int) $chunk['channel_index'] : null;
            foreach (is_array($chunk['words'] ?? null) ? $chunk['words'] : [] as $w) {
                if (!is_array($w) || ($w['type'] ?? 'word') !== 'word') {
                    continue;
                }
                $text = trim((string) ($w['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $channel = is_numeric($w['channel_index'] ?? null) ? (int) $w['channel_index'] : $chunkChannel;
                $words[] = [
                    'text' => $text,
                    'start' => (float) ($w['start'] ?? 0),
                    'end' => (float) ($w['end'] ?? ($w['start'] ?? 0)),
                    'who' => self::who($channel, (string) ($w['speaker_id'] ?? '')),
                ];
            }
        }
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $out = [];
        $line = null;
        foreach ($words as $w) {
            if ($line !== null && $line['who'] === $w['who'] && $w['start'] - $line['end'] <= self::GAP_SECONDS) {
                $line['words'][] = $w['text'];
                $line['end'] = max($line['end'], $w['end']);
                continue;
            }
            if ($line !== null) {
                $out[] = self::line($line);
            }
            $line = ['who' => $w['who'], 'start' => $w['start'], 'end' => $w['end'], 'words' => [$w['text']]];
        }
        if ($line !== null) {
            $out[] = self::line($line);
        }

        return $out;
    }

    /**
     * Summary and per-sentence sentiment from the transcript edit. Empty when the edit failed or is not JSON.
     *
     * @param array<string, mixed> $json
     * @return array{summary: string|null, sentences: list<array{text: string, sentiment: string}>}
     */
    public function parseEdit(array $json): array
    {
        $none = ['summary' => null, 'sentences' => []];
        $edit = null;
        foreach (self::chunks($json) as $chunk) {
            if (is_array($chunk['edited_transcript'] ?? null)) {
                $edit = $chunk['edited_transcript'];
                break;
            }
        }
        if ($edit === null || ($edit['kind'] ?? 'transcript') === 'error') {
            return $none;
        }
        $text = (string) ($edit['edited_text'] ?? '');
        $first = strpos($text, '{');
        $last = strrpos($text, '}');
        if ($first === false || $last === false || $last <= $first) {
            return $none;
        }
        try {
            $data = json_decode(substr($text, $first, $last - $first + 1), true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $none;
        }
        if (!is_array($data)) {
            return $none;
        }
        $summary = is_string($data['summary'] ?? null) ? trim($data['summary']) : '';
        $sentences = [];
        foreach (is_array($data['sentences'] ?? null) ? $data['sentences'] : [] as $s) {
            if (!is_array($s)) {
                continue;
            }
            $label = strtolower(trim((string) ($s['sentiment'] ?? '')));
            $said = trim((string) ($s['text'] ?? ''));
            if ($said !== '' && in_array($label, ['positive', 'negative', 'neutral'], true)) {
                $sentences[] = ['text' => $said, 'sentiment' => $label];
            }
        }

        return ['summary' => $summary !== '' ? $summary : null, 'sentences' => $sentences];
    }

    /**
     * Minutes counted against the tenant: the length of the file once, even on a stereo file, so both
     * vendors count the same call the same way.
     *
     * @param array<string, mixed> $json
     */
    public function usageSeconds(array $json, ?int $wavSeconds, bool $multichannel): int
    {
        if ($wavSeconds !== null && $wavSeconds > 0) {
            return $wavSeconds;
        }
        $reported = $json['audio_duration_secs'] ?? null;
        if (is_numeric($reported) && (float) $reported > 0) {
            // Their figure may add up every channel; our stereo files have two.
            $channels = $multichannel ? max(2, count(self::chunks($json))) : 1;

            return max(1, (int) round((float) $reported / $channels));
        }
        $end = 0.0;
        foreach ($this->mapUtterances($json) as $u) {
            $end = max($end, $u['end']);
        }

        return max(1, (int) round($end));
    }

    /** Seconds of audio in a PCM WAV file, from its header. Null when the header cannot be read. */
    public static function wavSeconds(string $path): ?int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $head = (string) fread($fh, 4096);
        fclose($fh);
        if (strlen($head) < 12 || !str_starts_with($head, 'RIFF') || substr($head, 8, 4) !== 'WAVE') {
            return null;
        }
        $byteRate = 0;
        $at = 12;
        while ($at + 8 <= strlen($head)) {
            $id = substr($head, $at, 4);
            $size = unpack('V', substr($head, $at + 4, 4))[1];
            if ($id === 'fmt ' && $at + 20 <= strlen($head)) {
                $byteRate = unpack('V', substr($head, $at + 16, 4))[1];
            }
            if ($id === 'data') {
                if ($byteRate <= 0) {
                    return null;
                }
                $left = (int) filesize($path) - ($at + 8);
                // Recordings still being written, or never closed, carry a zero or maximal size.
                if ($size <= 0 || $size > $left) {
                    $size = $left;
                }

                return max(1, (int) round($size / $byteRate));
            }
            $at += 8 + $size + ($size % 2);
        }

        return null;
    }

    /**
     * One body for a single channel or "combined", a list of chunks for "separate".
     *
     * @param array<string, mixed> $json
     * @return list<array<string, mixed>>
     */
    private static function chunks(array $json): array
    {
        if (is_array($json['transcripts'] ?? null)) {
            return array_values(array_filter($json['transcripts'], 'is_array'));
        }

        return [$json];
    }

    private static function who(?int $channel, string $speaker): string
    {
        if ($channel !== null) {
            return 'ch' . $channel;
        }
        if ($speaker === 'customer' || $speaker === 'agent') {
            return $speaker;
        }
        if (preg_match('/(\d+)$/', $speaker, $m) === 1) {
            return 'S' . $m[1];
        }

        return 'A';
    }

    /**
     * @param array{who: string, start: float, end: float, words: list<string>} $line
     * @return array{speaker: string, start: float, end: float, text: string, sentiment: string|null, party?: string}
     */
    private static function line(array $line): array
    {
        $text = preg_replace('/\s+([,.;:?!])/', '$1', implode(' ', $line['words'])) ?? '';
        $row = ['speaker' => $line['who'], 'start' => $line['start'], 'end' => $line['end'], 'text' => $text, 'sentiment' => null];
        $who = $line['who'];
        if (str_starts_with($who, 'ch') || $who === 'customer' || $who === 'agent') {
            $caller = $who === 'ch0' || $who === 'customer';
            $row['party'] = $caller ? 'a' : 'b';
            $row['speaker'] = $caller ? 'caller' : 'callee';
        }

        return $row;
    }

    /**
     * Each sentence label lands on the first line, in order, that contains that sentence.
     *
     * @param list<array<string, mixed>> $utterances
     * @param list<array{text: string, sentiment: string}> $sentences
     * @return list<array<string, mixed>>
     */
    public function applySentences(array $utterances, array $sentences): array
    {
        $plain = static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s))));
        $lines = array_map(static fn (array $u): string => $plain((string) ($u['text'] ?? '')), $utterances);
        $from = 0;
        foreach ($sentences as $s) {
            $needle = $plain($s['text']);
            if ($needle === '') {
                continue;
            }
            for ($i = $from, $n = count($utterances); $i < $n; $i++) {
                if ($lines[$i] !== '' && (str_contains($lines[$i], $needle) || str_contains($needle, $lines[$i]))) {
                    $utterances[$i]['sentiment'] ??= $s['sentiment'];
                    $from = $i;
                    break;
                }
            }
        }

        return $utterances;
    }

    /** @param list<array<string, mixed>> $utterances */
    private function overallFromUtterances(array $utterances): ?string
    {
        $counts = ['positive' => 0, 'negative' => 0, 'neutral' => 0];
        foreach ($utterances as $u) {
            $s = $u['sentiment'] ?? null;
            if (is_string($s) && isset($counts[$s])) {
                $counts[$s]++;
            }
        }
        if (array_sum($counts) === 0) {
            return null;
        }
        arsort($counts);

        return array_key_first($counts);
    }
}
