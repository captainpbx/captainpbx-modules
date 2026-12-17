<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;
use CaptainPbx\Modules\CaptainAi\Transcription\DeepgramDriver;

/** Deepgram: transcription, speech and voice agents with one key. Bridge adapter: portal-events/agent-deepgram.js. */
class DeepgramVendor implements TranscribesAudio, SpeaksText, RunsVoiceAgents, ReportsUsage, ExplainsProblems
{
    private const SPEAK = 'https://api.deepgram.com/v1/speak';

    private const PROJECTS = 'https://api.deepgram.com/v1/projects';

    private const MODELS = 'https://api.deepgram.com/v1/models';

    private const MODELS_V2 = 'https://api.deepgram.com/v2/models';

    private const SPEAK_V2 = 'https://api.deepgram.com/v2/speak';

    private const FAMILIES = ['aura-2' => 'Aura', 'flux' => 'Flux'];

    /** Used when the vendor's list cannot be read. The first one is the default voice. */
    private const VOICES = [
        ['id' => 'aura-2-thalia-en', 'label' => 'Thalia (English, warm)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-andromeda-en', 'label' => 'Andromeda (English, calm)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-helena-en', 'label' => 'Helena (English, friendly)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-asteria-en', 'label' => 'Asteria (English, clear)', 'language' => 'en', 'gender' => 'female'],
        ['id' => 'aura-2-apollo-en', 'label' => 'Apollo (English, confident)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-arcas-en', 'label' => 'Arcas (English, natural)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-aries-en', 'label' => 'Aries (English, steady)', 'language' => 'en', 'gender' => 'male'],
        ['id' => 'aura-2-celeste-es', 'label' => 'Celeste (Spanish)', 'language' => 'es', 'gender' => 'female'],
        ['id' => 'aura-2-estrella-es', 'label' => 'Estrella (Spanish)', 'language' => 'es', 'gender' => 'female'],
        ['id' => 'aura-2-nestor-es', 'label' => 'Nestor (Spanish)', 'language' => 'es', 'gender' => 'male'],
    ];

    /** Used when an agent has no voice of this vendor. Every language the vendor speaks. */
    private const AGENT_VOICES = [
        'bg' => 'flux-desislava-bg', 'bn' => 'flux-afsana-bn', 'ca' => 'flux-judit-ca', 'cs' => 'flux-jakub-cs', 'da' => 'flux-pernille-da',
        'de' => 'aura-2-aurelia-de', 'el' => 'flux-kostas-el', 'es' => 'aura-2-celeste-es', 'et' => 'flux-triin-et', 'fi' => 'flux-kirsi-fi',
        'fr' => 'aura-2-agathe-fr', 'gu' => 'flux-bhavna-gu', 'hi' => 'flux-anjali-hi', 'hr' => 'flux-danijela-hr', 'hu' => 'flux-eszter-hu',
        'id' => 'flux-dewi-id', 'it' => 'aura-2-cinzia-it', 'ja' => 'aura-2-ama-ja', 'kn' => 'flux-manjunath-kn', 'ko' => 'flux-eunji-ko',
        'lt' => 'flux-goda-lt', 'lv' => 'flux-agnese-lv', 'mr' => 'flux-pooja-mr', 'ms' => 'flux-izzah-ms', 'nl' => 'aura-2-beatrix-nl',
        'no' => 'flux-ida-no', 'pl' => 'flux-ewa-pl', 'pt' => 'flux-benedita-pt', 'ro' => 'flux-ioana-ro', 'ru' => 'flux-natalia-ru',
        'sk' => 'flux-dominika-sk', 'sl' => 'flux-katja-sl', 'sv' => 'flux-charlotta-sv', 'ta' => 'flux-kavya-ta', 'te' => 'flux-sravani-te',
        'tl' => 'flux-liezel-tl', 'tr' => 'flux-dilek-tr', 'uk' => 'flux-solomiya-uk', 'ur' => 'flux-ambreen-ur', 'vi' => 'flux-hoa-vi', 'zh' => 'flux-lijuan-zh',
    ];

    private const MODEL = '/^[A-Za-z0-9._:-]{1,64}$/';

    public function __construct(
        private readonly VendorHttp $http = new VendorHttp(),
    ) {
    }

    public function id(): string
    {
        return 'deepgram';
    }

    public function name(): string
    {
        return 'Deepgram';
    }

    public function blurb(): string
    {
        return 'Nova speech-to-text with speaker labels, Aura text-to-speech and live voice agents.';
    }

    public function checkKey(string $apiKey): string
    {
        return VendorHttp::keyStatus($this->get($apiKey, self::PROJECTS)[0]);
    }

    public function whyRefused(string $apiKey): string
    {
        [$code, $data] = $this->get($apiKey, self::PROJECTS);
        $project = $data['projects'][0]['project_id'] ?? '';
        if ($code !== 200 || $project === '') {
            return in_array($code, [401, 403], true) ? self::BAD_KEY : '';
        }
        // Keys without this right, and accounts that pay by invoice, show no balance. That is not a problem.
        [$code, $data] = $this->get($apiKey, self::PROJECTS . '/' . rawurlencode($project) . '/balances');
        $left = $code === 200 && is_array($data['balances'] ?? null) ? array_column($data['balances'], 'amount') : [];

        return $left !== [] && array_sum($left) <= 0 ? self::NO_CREDITS : '';
    }

    public function transcriptionModels(): array
    {
        return ['nova-3', 'nova-2', 'nova-2-phonecall'];
    }

    public function transcriber(string $apiKey): AiSttDriver
    {
        return new DeepgramDriver($apiKey);
    }

    public function speechVoices(string $apiKey): ?array
    {
        return $this->voices([self::MODELS => 'aura-2']);
    }

    /**
     * The lists are public, so they also work before a key is right.
     *
     * @param array<string, string> $lists address => voice family
     * @return list<array{id: string, label: string, language: string, gender?: string, sample?: string, group?: string}>
     */
    private function voices(array $lists): array
    {
        $out = [];
        foreach ($lists as $url => $family) {
            [$code, $json] = $this->http->getJson($url, [], 6);
            $out = [...$out, ...($code === 200 ? self::voicesFrom($json, $family) : [])];
        }

        return $out ?: self::VOICES;
    }

    /**
     * @param array<string, mixed> $json the vendor's model list
     * @return list<array{id: string, label: string, language: string, gender?: string, sample?: string, group?: string}>
     */
    public static function voicesFrom(array $json, string $family = 'aura-2'): array
    {
        $out = [];
        foreach (is_array($json['tts'] ?? null) ? $json['tts'] : [] as $v) {
            $id = is_array($v) ? (string) ($v['canonical_name'] ?? '') : '';
            if (preg_match('/^' . preg_quote($family, '/') . '-([a-z0-9]{2,32})-([a-z]{2})$/', $id, $m) !== 1) {
                continue;
            }
            $meta = is_array($v['metadata'] ?? null) ? $v['metadata'] : [];
            $tags = array_values(array_filter(is_array($meta['tags'] ?? null) ? $meta['tags'] : [], 'is_string'));
            $gender = in_array('feminine', $tags, true) ? 'female' : (in_array('masculine', $tags, true) ? 'male' : '');
            $about = array_filter([
                is_string($meta['accent'] ?? null) ? $meta['accent'] : '',
                $gender,
                array_values(array_diff($tags, ['feminine', 'masculine']))[0] ?? '',
            ], static fn (string $s): bool => $s !== '');
            $voice = ['id' => $id, 'label' => ucfirst($m[1]) . ($about !== [] ? ' (' . implode(', ', $about) . ')' : ''), 'language' => $m[2], 'group' => self::FAMILIES[$family] ?? $family];
            if ($gender !== '') {
                $voice['gender'] = $gender;
            }
            if (is_string($meta['sample'] ?? null) && str_starts_with($meta['sample'], 'https://')) {
                $voice['sample'] = $meta['sample'];
            }
            $out[$id] = $voice;
        }
        ksort($out);
        $first = self::VOICES[0]['id'];

        return array_values(isset($out[$first]) ? [$first => $out[$first]] + $out : $out);
    }

    public function speak(string $apiKey, string $voice, string $text): array
    {
        $r = $this->http->post(
            (str_starts_with($voice, 'flux-') ? self::SPEAK_V2 : self::SPEAK) . '?' . http_build_query(['model' => $voice, 'encoding' => 'linear16', 'sample_rate' => 8000, 'container' => 'wav']),
            ['Authorization: Token ' . $apiKey],
            ['text' => $text],
        );

        return VendorHttp::speech($r, $r['body']);
    }

    public function agentSettings(): array
    {
        return [
            ['key' => 'think_provider', 'label' => 'label.think_provider', 'help' => 'help.think_provider', 'type' => 'select', 'default' => 'open_ai', 'choices' => [
                ['value' => 'open_ai', 'label' => 'OpenAI'],
                ['value' => 'anthropic', 'label' => 'Anthropic'],
                ['value' => 'google', 'label' => 'Google'],
            ]],
            ['key' => 'think', 'label' => 'label.think_model', 'help' => 'help.think_model', 'type' => 'text', 'default' => 'gpt-4o-mini', 'pattern' => self::MODEL],
            ['key' => 'listen', 'label' => 'label.listen_model', 'help' => 'help.listen_choice', 'type' => 'select', 'default' => 'nova-3', 'choices' => [
                ['value' => 'nova-3', 'label' => 'Nova-3'],
                ['value' => 'flux-general-multi', 'label' => 'Flux'],
                ['value' => 'nova-2', 'label' => 'Nova-2'],
            ]],
            ['key' => 'training', 'label' => 'label.vendor_training', 'help' => 'help.vendor_training', 'type' => 'select', 'default' => 'no', 'choices' => [
                ['value' => 'no', 'label' => 'No'],
                ['value' => 'yes', 'label' => 'Yes'],
            ]],
        ];
    }

    public function agentVoices(string $apiKey): ?array
    {
        return $this->voices([self::MODELS => 'aura-2', self::MODELS_V2 => 'flux']);
    }

    public function agentVoice(string $voice, string $language): string
    {
        return preg_match('/^(aura|flux)-/', $voice) === 1 ? $voice : self::AGENT_VOICES[substr($language, 0, 2)] ?? self::VOICES[0]['id'];
    }

    public function agentConnection(string $apiKey, array $settings, array $state = []): array
    {
        return [
            'keep_private' => ($settings['training'] ?? 'no') !== 'yes',
            // The bridge reads these as cfg.models.
            'models' => ['listen' => $settings['listen'], 'think_provider' => $settings['think_provider'], 'think' => $settings['think']],
        ];
    }

    public function agentModel(array $settings): string
    {
        return $settings['think'] ?? '';
    }

    public function usageDay(string $apiKey, string $day, array $state = []): array
    {
        [$code, $data] = $this->get($apiKey, self::PROJECTS);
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
            [$code, $data] = $this->get($apiKey, self::PROJECTS . '/' . rawurlencode($projects[0]['project_id']) . '/usage/breakdown?' . http_build_query(['start' => $day, 'end' => $day, 'endpoint' => $endpoint]));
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

    /** @return array{status: string, totals: array<string, int>} */
    private static function failed(int $code): array
    {
        return ['status' => in_array($code, [401, 403], true) ? 'no_access' : 'error', 'totals' => []];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    protected function get(string $apiKey, string $url): array
    {
        return $this->http->getJson($url, ['Authorization: Token ' . $apiKey]);
    }
}
