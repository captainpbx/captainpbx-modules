<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

use RuntimeException;

/**
 * Every AI vendor Captain AI can use. The rest of the module asks this list what a vendor can do
 * and never checks vendor ids itself.
 */
class AiVendors
{
    /** Jobs a vendor can do; the names are kept in vendor rows and on screen. */
    public const JOBS = ['stt' => TranscribesAudio::class, 'speech' => SpeaksText::class, 'voice_agents' => RunsVoiceAgents::class];

    /** Shown as "coming later" so operators know they are planned. */
    private const PLANNED = [
        ['driver' => 'openai', 'name' => 'OpenAI Whisper', 'blurb' => 'Whisper-class transcription via API. Coming in a later Captain AI release.'],
        ['driver' => 'google', 'name' => 'Google Speech-to-Text', 'blurb' => 'Cloud Speech-to-Text. Coming in a later Captain AI release.'],
        ['driver' => 'amazon', 'name' => 'Amazon Transcribe', 'blurb' => 'AWS Transcribe. Coming in a later Captain AI release.'],
    ];

    /** @var array<string, AiVendor> */
    private array $vendors = [];

    /** @param list<AiVendor>|null $vendors null is every vendor below */
    public function __construct(?array $vendors = null, ?VendorHttp $http = null)
    {
        $http ??= new VendorHttp();
        foreach ($vendors ?? [new DeepgramVendor($http), new ElevenLabsVendor($http)] as $v) {
            $this->vendors[$v->id()] = $v;
        }
    }

    public function get(string $id): ?AiVendor
    {
        return $this->vendors[strtolower(trim($id))] ?? null;
    }

    /** Whether a vendor can do one job: stt, speech or voice_agents. */
    public function can(string $id, string $job): bool
    {
        $class = self::JOBS[$job] ?? null;

        return $class !== null && $this->get($id) instanceof $class;
    }

    public function transcription(string $id): TranscribesAudio
    {
        $v = $this->get($id);

        return $v instanceof TranscribesAudio ? $v : throw new RuntimeException('Unsupported driver');
    }

    public function speech(string $id): ?SpeaksText
    {
        $v = $this->get($id);

        return $v instanceof SpeaksText ? $v : null;
    }

    public function agents(string $id): ?RunsVoiceAgents
    {
        $v = $this->get($id);

        return $v instanceof RunsVoiceAgents ? $v : null;
    }

    public function usage(string $id): ?ReportsUsage
    {
        $v = $this->get($id);

        return $v instanceof ReportsUsage ? $v : null;
    }

    /**
     * The vendor list for the platform screen.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        $out = [];
        foreach ($this->vendors as $id => $v) {
            $models = $v instanceof TranscribesAudio ? $v->transcriptionModels() : [];
            $entry = [
                'driver' => $id,
                'name' => $v->name(),
                'blurb' => $v->blurb(),
                'available' => true,
                'default_model' => $models[0] ?? '',
                'models' => $models,
                'agent_settings' => $v instanceof RunsVoiceAgents ? array_map(static fn (array $f): array => array_diff_key($f, ['pattern' => 1]), $v->agentSettings()) : [],
            ];
            foreach (self::JOBS as $job => $class) {
                $entry[$job] = $v instanceof $class;
            }
            $out[] = $entry;
        }
        foreach (self::PLANNED as $p) {
            if (!isset($this->vendors[$p['driver']])) {
                $out[] = $p + ['available' => false, 'stt' => false, 'speech' => false, 'voice_agents' => false, 'default_model' => '', 'models' => [], 'agent_settings' => []];
            }
        }

        return $out;
    }

    /**
     * Saved agent settings with the vendor defaults filled in. Unknown keys are dropped.
     *
     * @param array<string, mixed> $saved
     * @return array<string, string>
     */
    public static function settings(RunsVoiceAgents $vendor, array $saved): array
    {
        $out = [];
        foreach ($vendor->agentSettings() as $f) {
            $v = is_scalar($saved[$f['key']] ?? null) ? trim((string) $saved[$f['key']]) : '';
            // A saved choice the vendor no longer has must not block later saves or reach a call.
            $out[$f['key']] = $v !== '' && self::fits($f, $v) ? $v : $f['default'];
        }

        return $out;
    }

    /** @param array<string, mixed> $f one field of agentSettings() */
    private static function fits(array $f, string $v): bool
    {
        return $f['type'] === 'select'
            ? in_array($v, array_column($f['choices'] ?? [], 'value'), true)
            : preg_match($f['pattern'] ?? '/^[A-Za-z0-9._:-]{1,64}$/', $v) === 1;
    }

    /**
     * Checks settings an operator sent. Empty, or a choice that no longer exists, means the default. Throws with a message for the screen.
     *
     * @param array<string, mixed> $in
     * @return array<string, string> only non-empty values
     */
    public static function cleanSettings(RunsVoiceAgents $vendor, array $in): array
    {
        $out = [];
        foreach ($vendor->agentSettings() as $f) {
            $v = is_scalar($in[$f['key']] ?? null) ? trim((string) $in[$f['key']]) : '';
            if ($v === '') {
                continue;
            }
            if (!self::fits($f, $v)) {
                if ($f['type'] === 'select') {
                    continue; // a page opened before the vendor's list changed still sends the old choice
                }
                throw new RuntimeException('Use a model name without spaces, or leave it empty');
            }
            $out[$f['key']] = $v;
        }

        return $out;
    }
}
