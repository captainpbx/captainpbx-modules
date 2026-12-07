<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

/** Reads the vendor's own usage numbers for one day. Read only. */
class UsageReportClient
{
    private const API = 'https://api.deepgram.com/v1/projects';

    /**
     * @return array{status: string, totals: array<string, int>} status is ok, no_access or error; seconds, characters and seconds
     */
    public function day(string $apiKey, string $day): array
    {
        [$code, $data] = $this->get($apiKey, self::API);
        $projects = $data['projects'] ?? null;
        if ($code !== 200 || !is_array($projects)) {
            return self::failed($code);
        }
        // A key that sees several projects would mix numbers from other work.
        if (count($projects) !== 1 || !is_string($projects[0]['project_id'] ?? null)) {
            return ['status' => 'no_access', 'totals' => []];
        }
        $totals = [];
        foreach (['transcription' => ['listen', 'hours', 3600], 'speech' => ['speak', 'tts_characters', 1], 'voice_agent' => ['agent', 'agent_hours', 3600]] as $feature => [$endpoint, $field, $unit]) {
            [$code, $data] = $this->get($apiKey, self::API . '/' . rawurlencode($projects[0]['project_id']) . '/usage/breakdown?' . http_build_query(['start' => $day, 'end' => $day, 'endpoint' => $endpoint]));
            if ($code !== 200 || !is_array($data['results'] ?? null)) {
                return self::failed($code);
            }
            $sum = 0.0;
            foreach ($data['results'] as $r) {
                $sum += is_array($r) && is_numeric($r[$field] ?? null) ? (float) $r[$field] : 0.0;
            }
            $totals[$feature] = (int) round($sum * $unit);
        }

        return ['status' => 'ok', 'totals' => $totals];
    }

    /** "ok", "no_access" or "error". */
    public function check(string $apiKey): string
    {
        [$code] = $this->get($apiKey, self::API);

        return $code === 200 ? 'ok' : self::failed($code)['status'];
    }

    /** @return array{status: string, totals: array<string, int>} */
    private static function failed(int $code): array
    {
        return ['status' => in_array($code, [401, 403], true) ? 'no_access' : 'error', 'totals' => []];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function get(string $apiKey, string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, []];
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Token ' . $apiKey, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;

        return [$code, is_array($data) ? $data : []];
    }
}
