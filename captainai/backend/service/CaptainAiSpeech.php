<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\SpeechUsageSource;
use CaptainPbx\Modules\CaptainAi\Vendors\RunsVoiceAgents;
use CaptainPbx\Modules\CaptainAi\Vendors\SpeaksText;

/**
 * Text-to-speech through the default Captain AI vendor, or the first one that can speak when the default
 * only transcribes. The vendor itself (SpeaksText) makes the audio and lists its voices.
 *
 * Output is 8 kHz, 16-bit mono WAV, which Asterisk plays without transcoding.
 */
final class CaptainAiSpeech implements SpeechSynthesizer, SpeechUsageSource
{
    /** Text longer than this is refused rather than billed by surprise. */
    private const MAX_CHARS = 1800;

    /** Account voices are read again after this long. */
    private const VOICE_TTL = 21600;

    /** Last good list, used while the vendor cannot be reached. */
    private const VOICE_KEEP = 2592000;

    public function __construct(
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiPolicy $policy,
        private readonly AppLogger $log,
        private readonly CaptainAiUsageService $usage,
        private readonly ?CaptainAiRedis $redis = null,
    ) {
    }

    /** @var array<string, list<array{id: string, label: string, language: string, gender?: string}>> */
    private array $voiceCache = [];

    /** @var array{module: string, type: string, id: string} */
    private array $source = ['module' => '', 'type' => '', 'id' => ''];

    private bool $asAgent = false;

    private string $language = 'en';

    public function forSource(string $module, string $type, string $id): SpeechSynthesizer
    {
        $copy = clone $this;
        $copy->source = ['module' => $module, 'type' => $type, 'id' => $id];

        return $copy;
    }

    /** Speaks with the voice and vendor of a voice agent, so recordings sound like the agent. */
    public function forAgent(string $agentId, string $language): self
    {
        $copy = clone $this;
        $copy->source = ['module' => 'captainai', 'type' => 'agent_line', 'id' => $agentId];
        $copy->asAgent = true;
        $copy->language = $language;

        return $copy;
    }

    /** Which vendor and voice a voice agent speaks with now, as one word. Empty when no vendor runs agents. */
    public function agentSound(string $voice): string
    {
        $s = $this->speaker();

        return $s === null ? '' : $s['driver'] . ':' . ($s['vendor'] instanceof RunsVoiceAgents ? $s['vendor']->agentVoice($voice, $this->language) : $voice);
    }

    /** @return array{driver: string, api_key: string, vendor: SpeaksText}|null */
    private function speaker(): ?array
    {
        if (!$this->asAgent) {
            return $this->vendors->speechCredentials();
        }
        $agents = $this->vendors->agentCredentials();
        if ($agents === null) {
            // No agent can talk yet, and the voice depends on the vendor that will run them.
            return null;
        }

        return $agents['vendor'] instanceof SpeaksText
            ? ['driver' => $agents['driver'], 'api_key' => $agents['api_key'], 'vendor' => $agents['vendor']]
            : $this->vendors->speechCredentials();
    }

    public function available(string $tenantId): bool
    {
        if ($this->speaker() === null) {
            return false;
        }

        return $this->policy->tenantEntitled($tenantId);
    }

    public function voices(): array
    {
        $creds = $this->vendors->speechCredentials();

        return $creds === null ? [] : $this->voicesOf($creds['vendor'], $creds['api_key']);
    }

    /** @return list<array{id: string, label: string, language: string, gender?: string, sample?: string}> */
    public function agentVoices(RunsVoiceAgents $vendor, string $apiKey): array
    {
        return $this->cached('agent:' . $vendor->id(), $apiKey, static fn (): ?array => $vendor->agentVoices($apiKey));
    }

    /**
     * A saved voice another vendor owns (or one since removed) becomes a voice of the same language,
     * then the first one.
     *
     * @param list<array{id: string, label: string, language: string, gender?: string}> $voices
     */
    public static function pickVoice(array $voices, string $wanted): ?string
    {
        if ($voices === []) {
            return null;
        }
        $ids = array_column($voices, 'id');
        if ($wanted !== '' && in_array($wanted, $ids, true)) {
            return $wanted;
        }
        if (preg_match('/-([a-z]{2})$/', $wanted, $m) === 1) {
            foreach ($voices as $v) {
                if (($v['language'] ?? '') === $m[1]) {
                    return (string) $v['id'];
                }
            }
        }

        return (string) $ids[0];
    }

    /** @return list<array{id: string, label: string, language: string, gender?: string}> */
    private function voicesOf(SpeaksText $vendor, string $apiKey): array
    {
        return $this->cached($vendor->id(), $apiKey, static fn (): ?array => $vendor->speechVoices($apiKey));
    }

    /**
     * @param callable(): ?list<array{id: string, label: string, language: string, gender?: string, sample?: string}> $read
     * @return list<array{id: string, label: string, language: string, gender?: string, sample?: string}>
     */
    private function cached(string $driver, string $apiKey, callable $read): array
    {
        $key = 'captainai:voices3:' . $driver . ':' . substr(hash('sha256', $apiKey), 0, 16);
        if (isset($this->voiceCache[$key])) {
            return $this->voiceCache[$key];
        }
        $cached = $this->redis?->cacheGet($key);
        $list = is_string($cached) ? json_decode($cached, true) : null;
        if (!is_array($list)) {
            $list = $read();
            if ($list !== null) {
                $json = json_encode($list, JSON_THROW_ON_ERROR);
                $this->redis?->cacheSet($key, $json, self::VOICE_TTL);
                $this->redis?->cacheSet($key . ':last', $json, self::VOICE_KEEP);
            } else {
                $this->log->warning('captainai', 'speech', 'Voice list could not be read from the vendor', ['driver' => $driver]);
                $last = $this->redis?->cacheGet($key . ':last');
                $list = is_string($last) ? json_decode($last, true) : null;
            }
        }
        $list = is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
        $this->voiceCache[$key] = $list;

        return $list;
    }

    public function synthesize(string $tenantId, string $text, string $voice, string $destPath): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_CHARS || !$this->available($tenantId)) {
            return false;
        }
        $creds = $this->speaker();
        if ($creds === null) {
            return false;
        }
        $picked = $this->asAgent && $creds['vendor'] instanceof RunsVoiceAgents
            ? $creds['vendor']->agentVoice($voice, $this->language)
            : self::pickVoice($this->voicesOf($creds['vendor'], $creds['api_key']), $voice);
        if ($picked === null) {
            $this->log->warning('captainai', 'speech', 'Text-to-speech has no voice to use', ['tenant_id' => $tenantId, 'driver' => $creds['driver']]);

            return false;
        }
        $voice = $picked;
        $r = $creds['vendor']->speak($creds['api_key'], $voice, $text);
        try {
            $this->usage->record($tenantId, [
                'request_key' => 'tts:' . Ulid::generate(),
                'feature' => 'speech',
                'unit' => 'characters',
                'quantity' => $r['ok'] || $r['maybe_billed'] ? mb_strlen($text) : 0,
                'estimated' => !$r['ok'] && $r['maybe_billed'],
                'result' => $r['ok'] ? 'success' : ($r['maybe_billed'] ? 'unknown' : 'failed'),
                'vendor' => $creds['driver'],
                'model' => $voice,
                'vendor_request_id' => $r['request_id'],
                'source_module' => $this->source['module'],
                'source_type' => $this->source['type'],
                'source_id' => $this->source['id'],
            ]);
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'usage', 'Speech usage was not saved', [
                'tenant_id' => $tenantId,
                'vendor_request_id' => $r['request_id'],
                'characters' => mb_strlen($text),
                'error' => $e->getMessage(),
            ]);
        }
        $audio = $r['audio'];
        if (!$r['ok']) {
            $this->log->warning('captainai', 'speech', 'Text-to-speech failed', [
                'tenant_id' => $tenantId,
                'voice' => $voice,
                'http' => $r['http'],
                'error' => $r['error'],
            ]);

            return false;
        }
        $dir = dirname($destPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $destPath . '.part';
        if (file_put_contents($tmp, $audio) === false) {
            return false;
        }

        return rename($tmp, $destPath);
    }
}
