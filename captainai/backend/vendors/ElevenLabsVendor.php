<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

use CaptainPbx\Modules\CaptainAi\Agent\AgentActions;
use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Transcription\ElevenLabsDriver;

/** ElevenLabs: Scribe transcription and speech with the voices on the account. */
class ElevenLabsVendor implements TranscribesAudio, SpeaksText, PreparesVoiceAgents, ReportsUsage, ExplainsProblems
{
    private const SPEAK = 'https://api.elevenlabs.io/v1/text-to-speech/';

    private const VOICES = 'https://api.elevenlabs.io/v2/voices';

    /** Fast, cheap and speaks every language the vendor supports. */
    public const SPEECH_MODEL = 'eleven_flash_v2_5';

    private const SUBSCRIPTION = 'https://api.elevenlabs.io/v1/user/subscription';

    private const AGENTS = 'https://api.elevenlabs.io/v1/convai/agents';

    private const TOOLS = 'https://api.elevenlabs.io/v1/convai/tools';

    private const CONVERSATIONS = 'https://api.elevenlabs.io/v1/convai/conversations';

    /** Their own default voice, present on every account. */
    private const AGENT_VOICE = 'cjVigY5qzO86Huf0OWal';

    /** Languages their voice agents speak (agent API, 2026-12). */
    private const AGENT_LANGUAGES = ['en', 'ar', 'bg', 'cs', 'da', 'de', 'el', 'es', 'fi', 'fr', 'hi', 'hr', 'hu', 'id', 'it', 'ja', 'ko', 'ms', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sk', 'sv', 'ta', 'tr', 'uk', 'vi', 'zh'];

    public function __construct(
        private readonly VendorHttp $http = new VendorHttp(),
    ) {
    }

    public function id(): string
    {
        return 'elevenlabs';
    }

    public function name(): string
    {
        return 'ElevenLabs';
    }

    public function blurb(): string
    {
        return 'Scribe speech-to-text with speaker labels, and text-to-speech and voice agents with the voices on your account. For voice agents, the API key needs write access to ElevenAgents.';
    }

    public function checkKey(string $apiKey): string
    {
        return (new ElevenLabsDriver($apiKey))->checkKey();
    }

    /**
     * Most keys may not read the subscription, so then one short sound is asked for: it costs at most one
     * credit, and an empty account says so.
     */
    public function whyRefused(string $apiKey): string
    {
        $headers = ['xi-api-key: ' . $apiKey];
        [$code, $sub] = $this->http->getJson(self::SUBSCRIPTION, $headers, 5);
        if ($code === 200 && isset($sub['character_count'], $sub['character_limit'])) {
            return $sub['character_count'] >= $sub['character_limit'] && empty($sub['can_extend_character_limit']) ? self::NO_CREDITS : '';
        }
        $r = $this->http->post(self::SPEAK . self::AGENT_VOICE . '?output_format=pcm_8000', $headers, ['text' => '.', 'model_id' => self::SPEECH_MODEL], 5);
        if ($r['ok']) {
            return '';
        }
        $d = json_decode($r['body'], true)['detail'] ?? null;
        $why = is_array($d) ? [$d['code'] ?? '', $d['status'] ?? ''] : [];

        return match (true) {
            in_array('quota_exceeded', $why, true) => self::NO_CREDITS,
            in_array('invalid_api_key', $why, true) => self::BAD_KEY,
            $r['http'] === 429 => self::BUSY,
            default => '',
        };
    }

    public function transcriptionModels(): array
    {
        return ['scribe_v2', 'scribe_v3'];
    }

    public function transcriber(string $apiKey): AiSttDriver
    {
        return new ElevenLabsDriver($apiKey);
    }

    public function speak(string $apiKey, string $voice, string $text): array
    {
        // Raw 16-bit PCM at 8 kHz; the WAV header is added here.
        $r = $this->http->post(
            self::SPEAK . rawurlencode($voice) . '?' . http_build_query(['output_format' => 'pcm_8000']),
            ['xi-api-key: ' . $apiKey],
            ['text' => $text, 'model_id' => self::SPEECH_MODEL],
        );
        $audio = $r['ok'] && $r['body'] !== '' && !str_starts_with($r['body'], 'RIFF') ? VendorHttp::wav8k($r['body']) : $r['body'];

        return VendorHttp::speech($r, $audio);
    }

    public function speechVoices(string $apiKey): ?array
    {
        $out = [];
        $token = null;
        for ($page = 0; $page < 5; $page++) {
            $query = ['page_size' => 100] + ($token !== null ? ['next_page_token' => $token] : []);
            [$code, $json] = $this->http->getJson(self::VOICES . '?' . http_build_query($query), ['xi-api-key: ' . $apiKey], 8);
            if ($code !== 200 || $json === []) {
                return $page === 0 ? null : $out;
            }
            $out = [...$out, ...self::voicesFrom($json)];
            $token = is_string($json['next_page_token'] ?? null) && !empty($json['has_more']) ? $json['next_page_token'] : null;
            if ($token === null) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $json one page of the voices list
     * @return list<array{id: string, label: string, language: string, gender?: string}>
     */
    public static function voicesFrom(array $json): array
    {
        $out = [];
        foreach (is_array($json['voices'] ?? null) ? $json['voices'] : [] as $v) {
            if (!is_array($v)) {
                continue;
            }
            $id = (string) ($v['voice_id'] ?? '');
            $name = trim((string) ($v['name'] ?? ''));
            if (preg_match('/^[A-Za-z0-9]{8,64}$/', $id) !== 1 || $name === '') {
                continue;
            }
            $labels = is_array($v['labels'] ?? null) ? $v['labels'] : [];
            $lang = strtolower(substr((string) ($labels['language'] ?? ''), 0, 2));
            $extra = array_values(array_filter([
                ucfirst(trim((string) ($labels['accent'] ?? ''))),
                trim((string) ($labels['descriptive'] ?? $labels['description'] ?? '')),
            ], static fn (string $s): bool => $s !== ''));
            $voice = [
                'id' => $id,
                'label' => $extra !== [] ? $name . ' (' . implode(', ', $extra) . ')' : $name,
                // The model speaks the language of the text with any voice.
                'language' => preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : 'en',
            ];
            $gender = strtolower((string) ($labels['gender'] ?? ''));
            if (in_array($gender, ['female', 'male'], true)) {
                $voice['gender'] = $gender;
            }
            if (is_string($v['preview_url'] ?? null) && str_starts_with($v['preview_url'], 'https://')) {
                $voice['sample'] = $v['preview_url'];
            }
            $out[] = $voice;
        }

        return $out;
    }

    public function agentSettings(): array
    {
        return [
            ['key' => 'think', 'label' => 'label.think_model', 'help' => 'help.think_choice', 'type' => 'select', 'default' => 'gemini-3.5-flash', 'choices' => [
                ['value' => 'gemini-3.5-flash', 'label' => 'Gemini 3.5 Flash'],
                ['value' => 'gemini-3.5-flash-lite', 'label' => 'Gemini 3.5 Flash Lite'],
                ['value' => 'gpt-5.4-mini', 'label' => 'GPT-5.4 mini'],
                ['value' => 'claude-haiku-5-5', 'label' => 'Claude Haiku 5.5'],
            ]],
            ['key' => 'speech', 'label' => 'label.speech_model', 'help' => 'help.speech_choice', 'type' => 'select', 'default' => 'v4_turbo', 'choices' => [
                ['value' => 'v4_turbo', 'label' => 'v4 Turbo'],
                ['value' => 'flash', 'label' => 'Flash'],
            ]],
            ['key' => 'keep_days', 'label' => 'label.vendor_keeps', 'help' => 'help.vendor_keeps', 'type' => 'select', 'default' => '3', 'choices' => [
                ['value' => '3', 'label' => '3'],
                ['value' => '7', 'label' => '7'],
                ['value' => '30', 'label' => '30'],
            ]],
        ];
    }

    public function agentVoices(string $apiKey): ?array
    {
        $voices = $this->speechVoices($apiKey);

        // Any voice speaks any language; its own language comes first.
        return $voices === null ? null : array_map(static fn (array $v): array => $v + ['languages' => self::AGENT_LANGUAGES], $voices);
    }

    public function agentVoice(string $voice, string $language): string
    {
        return preg_match('/^[A-Za-z0-9]{15,32}$/', $voice) === 1 ? $voice : self::AGENT_VOICE;
    }

    public function agentConnection(string $apiKey, array $settings, array $state = []): array
    {
        return ['vendor_agent' => (string) ($state['agent_id'] ?? ''), 'speech' => $settings['speech'] ?? 'v4_turbo'];
    }

    public function agentModel(array $settings): string
    {
        return $settings['think'] ?? '';
    }

    public function setupVersion(array $settings): string
    {
        return substr(hash('sha256', json_encode([self::tools(), $this->agentBody($settings, [])], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** State: agent_id and tools (name => id). Only what is named there is ever changed on the account. */
    public function setup(string $apiKey, array $settings, array $state): array
    {
        $id = (string) ($state['agent_id'] ?? '');
        if ($id !== '' && ($state['version'] ?? '') === $this->setupVersion($settings)) {
            $code = $this->http->getJson(self::AGENTS . '/' . rawurlencode($id), ['xi-api-key: ' . $apiKey])[0];
            if ($code === 200) {
                return $state;
            }
            if (self::unsure($code)) {
                throw new \RuntimeException(self::problem($code, null));
            }
        }
        $old = is_array($state['tools'] ?? null) ? $state['tools'] : [];
        $tools = $made = [];
        try {
            foreach (self::tools() as $t) {
                $had = (string) ($old[$t['name']] ?? '');
                $tools[$t['name']] = $this->put($apiKey, self::TOOLS, $had, ['tool_config' => $t], 'id');
                if ($tools[$t['name']] !== $had) {
                    $made[] = $tools[$t['name']];
                }
            }
            $id = $this->put($apiKey, self::AGENTS, $id, $this->agentBody($settings, array_values($tools)), 'agent_id');
        } catch (\RuntimeException $e) {
            $this->removeSetup($apiKey, ['tools' => $made]);

            throw $e;
        }

        return ['agent_id' => $id, 'tools' => $tools];
    }

    public function removeSetup(string $apiKey, array $state): void
    {
        $urls = ($state['agent_id'] ?? '') !== '' ? [self::AGENTS . '/' . rawurlencode((string) $state['agent_id'])] : [];
        foreach (is_array($state['tools'] ?? null) ? $state['tools'] : [] as $tool) {
            $urls[] = self::TOOLS . '/' . rawurlencode((string) $tool);
        }
        foreach ($urls as $url) {
            $this->http->send('DELETE', $url, ['xi-api-key: ' . $apiKey], null, 10);
        }
    }

    /**
     * Updates something on the account, or makes it when it is gone (or the key belongs to another account).
     *
     * @param array<string, mixed> $body
     * @return string its id
     */
    private function put(string $apiKey, string $url, string $id, array $body, string $idField): string
    {
        $headers = ['xi-api-key: ' . $apiKey];
        if ($id !== '') {
            $r = $this->http->send('PATCH', $url . '/' . rawurlencode($id), $headers, $body, 20);
            if ($r['ok']) {
                return $id;
            }
            if (self::unsure($r['http'])) {
                throw new \RuntimeException(self::problem($r['http'], json_decode($r['body'], true)));
            }
        }
        $r = $this->http->send('POST', $url === self::AGENTS ? $url . '/create' : $url, $headers, $body, 20);
        $json = json_decode($r['body'], true);
        $new = is_array($json) && is_string($json[$idField] ?? null) ? $json[$idField] : '';
        if (!$r['ok'] || $new === '') {
            throw new \RuntimeException(self::problem($r['http'], $json));
        }

        return $new;
    }

    /** No answer about the id itself. Any other refusal can mean it belongs to the account of an earlier key: then a new one is made. */
    private static function unsure(int $http): bool
    {
        return $http === 0 || $http >= 500 || in_array($http, [401, 429], true);
    }

    private static function problem(int $code, mixed $json): string
    {
        return match (true) {
            in_array($code, [401, 403], true) => 'ElevenLabs did not allow this' . (preg_match('/missing the permission ([a-z_]+)/', self::reason($json), $m) === 1 ? ' (the key has no ' . $m[1] . ' permission)' : '') . '. Give the API key write access to ElevenAgents and read access to Voices, then save again.',
            $code === 0 || $code >= 500 => 'ElevenLabs could not be reached. Try again in a moment.',
            default => 'ElevenLabs could not prepare voice agents (' . $code . '): ' . self::reason($json),
        };
    }

    /** Yesterday's voice agent time, from the calls of our own agent only. */
    public function usageDay(string $apiKey, string $day, array $state = []): array
    {
        $agent = (string) ($state['agent_id'] ?? '');
        if ($agent === '') {
            return ['status' => 'ok', 'totals' => []];
        }
        $from = (int) strtotime($day . ' 00:00:00 UTC');
        $seconds = 0;
        $cursor = null;
        for ($page = 0; $page < 200; $page++) {
            $query = ['agent_id' => $agent, 'call_start_after_unix' => $from, 'call_start_before_unix' => $from + 86399, 'page_size' => 100] + ($cursor !== null ? ['cursor' => $cursor] : []);
            [$code, $json] = $this->http->getJson(self::CONVERSATIONS . '?' . http_build_query($query), ['xi-api-key: ' . $apiKey]);
            if ($code !== 200 || !is_array($json['conversations'] ?? null)) {
                return ['status' => in_array($code, [401, 403], true) ? 'no_access' : 'error', 'totals' => []];
            }
            foreach ($json['conversations'] as $c) {
                $seconds += is_array($c) && is_numeric($c['call_duration_secs'] ?? null) ? (int) $c['call_duration_secs'] : 0;
            }
            $cursor = !empty($json['has_more']) && is_string($json['next_cursor'] ?? null) ? $json['next_cursor'] : null;
            if ($cursor === null) {
                return ['status' => 'ok', 'totals' => ['voice_agent' => $seconds]];
            }
        }

        return ['status' => 'error', 'totals' => []];
    }

    /**
     * One agent on the account serves every call: prompt, greeting, language and voice come with the call,
     * so nothing about an organization is stored in it. Only signed-in connections may use it.
     *
     * @param array<string, string> $settings
     * @param list<string> $tools ids
     * @return array<string, mixed>
     */
    private function agentBody(array $settings, array $tools): array
    {
        return [
            'name' => 'CaptainPBX voice agent (made by the phone system, do not edit)',
            'conversation_config' => [
                'asr' => ['user_input_audio_format' => 'ulaw_8000'],
                // The phone system ends silent calls itself, so the vendor must not start talking into them.
                'turn' => ['turn_timeout' => 30, 'silence_end_call_timeout' => -1, 'speculative_turn' => false],
                'tts' => ['model_id' => 'eleven_v4_turbo', 'voice_id' => self::AGENT_VOICE, 'agent_output_audio_format' => 'ulaw_8000'],
                'conversation' => [
                    'max_duration_seconds' => 3900,
                    'client_events' => ['conversation_initiation_metadata', 'ping', 'audio', 'interruption', 'vad_score', 'user_transcript', 'agent_response', 'agent_response_correction', 'agent_response_complete', 'client_tool_call', 'client_error'],
                ],
                'agent' => [
                    'first_message' => '{{greeting}}',
                    'dynamic_variables' => ['dynamic_variable_placeholders' => ['greeting' => 'Hello']],
                    'language' => 'en',
                    'prompt' => ['prompt' => 'Follow the instructions given with the call.', 'llm' => $settings['think'] ?? 'gemini-3.5-flash', 'tool_ids' => $tools],
                ],
            ],
            'platform_settings' => [
                'auth' => ['enable_auth' => true],
                'overrides' => ['conversation_config_override' => [
                    'agent' => ['language' => true, 'prompt' => ['prompt' => true]],
                    'tts' => ['voice_id' => true, 'model_id' => true],
                ]],
                // A caller must never wait in the vendor's queue: no line means our fallback at once.
                'queueing_config' => ['enabled' => false],
                'call_limits' => ['bursting_enabled' => false],
                'privacy' => ['record_voice' => false, 'retention_days' => (int) ($settings['keep_days'] ?? 3)],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function tools(): array
    {
        return array_map(static fn (array $a): array => [
            'type' => 'client',
            'name' => $a['name'],
            'description' => $a['description'],
            'parameters' => $a['parameters'],
            'expects_response' => true,
            'response_timeout_secs' => 10,
            'pre_tool_speech' => 'off',
        ], AgentActions::all());
    }

    private static function reason(mixed $json): string
    {
        $d = is_array($json) ? ($json['detail'] ?? '') : '';
        $text = is_string($d) ? $d : (string) (is_array($d) ? ($d['message'] ?? $d[0]['msg'] ?? '') : '');

        return $text !== '' ? mb_substr($text, 0, 200) : 'unknown reason';
    }
}
