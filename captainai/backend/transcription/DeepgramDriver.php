<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcription;

final class DeepgramDriver implements AiSttDriver
{
    public function __construct(
        private readonly string $apiKey,
    ) {
    }

    public function id(): string
    {
        return 'deepgram';
    }

    public function transcribe(string $audioPath, array $options): array
    {
        if ($this->apiKey === '' || !is_file($audioPath)) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => 0, 'error' => 'Missing API key or audio'];
        }
        $model = (string) ($options['model'] ?? 'nova-3');
        $language = (string) ($options['language'] ?? 'en');
        $diarize = !empty($options['diarize']);
        $sentiment = !empty($options['sentiment']);
        $multichannel = !empty($options['multichannel']);
        $lang = strtolower($language);
        $query = http_build_query(array_filter([
            'model' => $model,
            'language' => $language !== '' ? $language : null,
            'diarize' => ($diarize && !$multichannel) ? 'true' : 'false',
            'multichannel' => $multichannel ? 'true' : null,
            'punctuate' => 'true',
            'utterances' => 'true',
            'smart_format' => 'true',
            'sentiment' => $sentiment ? 'true' : null,
            // One short summary for the whole recording, including both channels.
            'summarize' => ($lang === '' || str_starts_with($lang, 'en')) ? 'v2' : null,
        ], static fn ($v) => $v !== null && $v !== ''));

        $body = file_get_contents($audioPath);
        if ($body === false) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => 0, 'error' => 'Cannot read audio'];
        }
        $usageSeconds = $this->estimateSeconds($audioPath, strlen($body));

        $ch = curl_init('https://api.deepgram.com/v1/listen?' . $query);
        if ($ch === false) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => $usageSeconds, 'error' => 'curl init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . $this->apiKey,
                'Content-Type: application/octet-stream',
            ],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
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
                'error' => $err !== '' ? $err : ('Deepgram HTTP ' . $code . ' ' . (is_string($resp) ? substr($resp, 0, 200) : '')),
            ];
        }
        try {
            /** @var array<string, mixed> $json */
            $json = json_decode($resp, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            return ['success' => false, 'utterances' => [], 'usage_seconds' => $usageSeconds, 'maybe_billed' => true, 'error' => $e->getMessage()];
        }

        $utterances = $this->mapUtterances($json, $multichannel);
        if ($utterances === []) {
            $channels = $json['results']['channels'] ?? [];
            if (is_array($channels)) {
                foreach ($channels as $i => $channel) {
                    $alt = is_array($channel) ? ($channel['alternatives'][0]['transcript'] ?? '') : '';
                    if (!is_string($alt) || $alt === '') {
                        continue;
                    }
                    $row = ['speaker' => 'A', 'start' => 0.0, 'end' => (float) $usageSeconds, 'text' => $alt];
                    if ($multichannel) {
                        $row['party'] = (int) $i === 0 ? 'a' : 'b';
                        $row['speaker'] = (int) $i === 0 ? 'caller' : 'callee';
                    }
                    $utterances[] = $row;
                }
            }
        }
        $dgDuration = (int) round((float) ($json['metadata']['duration'] ?? $usageSeconds));

        return [
            'success' => true,
            'utterances' => $utterances,
            'usage_seconds' => max(1, $dgDuration),
            'request_id' => is_string($json['metadata']['request_id'] ?? null) ? $json['metadata']['request_id'] : null,
            'sentiment_overall' => $this->overallFromUtterances($utterances),
            'summary' => $this->extractSummary($json),
            'raw' => $json,
        ];
    }

    /**
     * Deepgram `summarize=v2` returns `results.summary.short`.
     *
     * @param array<string, mixed> $json
     */
    public function extractSummary(array $json): ?string
    {
        $summary = $json['results']['summary'] ?? null;
        if (!is_array($summary)) {
            return null;
        }
        if (isset($summary['result']) && (string) $summary['result'] !== '' && (string) $summary['result'] !== 'success') {
            return null;
        }
        $short = trim((string) ($summary['short'] ?? ''));

        return $short !== '' ? $short : null;
    }

    /**
     * Left channel (0) is the caller. Right channel (1) is the callee.
     *
     * @param array<string, mixed> $json
     * @return list<array{speaker: string, start: float, end: float, text: string, sentiment: string|null, party?: string}>
     */
    public function mapUtterances(array $json, bool $multichannel): array
    {
        $utterances = [];
        $rawUtt = $json['results']['utterances'] ?? null;
        if (is_array($rawUtt)) {
            foreach ($rawUtt as $u) {
                if (!is_array($u)) {
                    continue;
                }
                $sentiment = $this->mapSentiment($u['sentiment'] ?? $u['sentiments'] ?? null);
                if ($sentiment === null && isset($u['sentiment_score'])) {
                    $sentiment = $this->mapSentiment($u['sentiment_score']);
                }
                if ($sentiment === null && is_array($u['words'] ?? null)) {
                    $sentiment = $this->sentimentFromWords($u['words']);
                }
                $row = [
                    'speaker' => isset($u['speaker']) ? 'S' . (string) $u['speaker'] : 'A',
                    'start' => (float) ($u['start'] ?? 0),
                    'end' => (float) ($u['end'] ?? 0),
                    'text' => (string) ($u['transcript'] ?? ''),
                    'sentiment' => $sentiment,
                ];
                $score = $this->sentimentScore($u);
                if ($score !== null) {
                    $row['sentiment_score'] = $score;
                }
                if ($multichannel) {
                    $channel = $this->channelIndex($u);
                    $row['party'] = $channel === 0 ? 'a' : 'b';
                    $row['speaker'] = $channel === 0 ? 'caller' : 'callee';
                }
                $utterances[] = $row;
            }
        }

        return $utterances;
    }

    /** @param array<string, mixed> $utterance */
    private function channelIndex(array $utterance): int
    {
        if (isset($utterance['channel']) && is_numeric($utterance['channel'])) {
            return (int) $utterance['channel'];
        }
        if (is_array($utterance['words'] ?? null)) {
            foreach ($utterance['words'] as $word) {
                if (is_array($word) && isset($word['channel']) && is_numeric($word['channel'])) {
                    return (int) $word['channel'];
                }
            }
        }

        return 0;
    }

    private function estimateSeconds(string $path, int $bytes): int
    {
        // Rough WAV 8kHz mono 16-bit ≈ 16000 bytes/sec; fallback minimum 1s
        if ($bytes > 44) {
            return max(1, (int) round(($bytes - 44) / 16000));
        }

        return 1;
    }

    /** @param array<string, mixed> $utterance */
    private function sentimentScore(array $utterance): ?float
    {
        if (isset($utterance['sentiment_score']) && is_numeric($utterance['sentiment_score'])) {
            return (float) $utterance['sentiment_score'];
        }
        $nested = $utterance['sentiments'] ?? $utterance['sentiment'] ?? null;
        if (is_array($nested)) {
            $average = is_array($nested['average'] ?? null) ? $nested['average'] : $nested;
            if (isset($average['sentiment_score']) && is_numeric($average['sentiment_score'])) {
                return (float) $average['sentiment_score'];
            }
        }

        return null;
    }

    /** @param list<mixed> $words */
    private function sentimentFromWords(array $words): ?string
    {
        $counts = ['positive' => 0, 'negative' => 0, 'neutral' => 0];
        foreach ($words as $word) {
            if (!is_array($word)) {
                continue;
            }
            $mapped = $this->mapSentiment($word['sentiment'] ?? $word['sentiment_score'] ?? null);
            if ($mapped !== null && isset($counts[$mapped])) {
                $counts[$mapped]++;
            }
        }
        $total = array_sum($counts);
        if ($total === 0) {
            return null;
        }
        arsort($counts);

        return array_key_first($counts);
    }

    private function mapSentiment(mixed $raw): ?string
    {
        if (is_array($raw)) {
            if (isset($raw['average']) && is_array($raw['average'])) {
                return $this->mapSentiment($raw['average']['sentiment'] ?? $raw['average']['sentiment_score'] ?? null);
            }

            return $this->mapSentiment($raw['sentiment'] ?? $raw['sentiment_score'] ?? null);
        }
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $s = strtolower((string) $raw);
        if (str_contains($s, 'pos') || (is_numeric($raw) && (float) $raw > 0.2)) {
            return 'positive';
        }
        if (str_contains($s, 'neg') || (is_numeric($raw) && (float) $raw < -0.2)) {
            return 'negative';
        }
        if ($s !== '') {
            return 'neutral';
        }

        return null;
    }

    /** @param list<array{sentiment?: string|null}> $utterances */
    private function overallFromUtterances(array $utterances): ?string
    {
        $counts = ['positive' => 0, 'negative' => 0, 'neutral' => 0];
        foreach ($utterances as $u) {
            $s = $u['sentiment'] ?? null;
            if (is_string($s) && isset($counts[$s])) {
                $counts[$s]++;
            }
        }
        $total = array_sum($counts);
        if ($total === 0) {
            return null;
        }
        arsort($counts);

        return array_key_first($counts);
    }
}
