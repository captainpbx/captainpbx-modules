<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\Modules\Sounds\Events\AnswerGreetingEventConsumer;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PromptService implements PromptLookup
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TenantMediaPaths $paths,
        private readonly MediaConvert $convert,
        private readonly ApplyState $apply,
        private readonly SpeechSynthesizer $speech,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();

        return array_map(
            fn (array $r): array => $this->hydrate($r),
            $this->factory->tenant('prompts', $ctx)->filter([], 'name'),
        );
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, ?UploadedFile $file = null): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['Name is required']]);
        }
        $this->assertNameAvailable($ctx, $name);
        $fields = [
            'name' => $name,
            'description' => trim((string) ($payload['description'] ?? '')),
            'status' => 'ready',
            'duration_ms' => null,
            'formats_json' => json_encode(['wav' => 'prompt.wav'], JSON_THROW_ON_ERROR),
            'source' => $this->resolveSource($payload, $file !== null),
            'checksum' => null,
            'filename' => null,
            'bytes' => null,
        ];
        $id = $this->factory->tenant('prompts', $ctx)->insert($fields);
        try {
            if ($file !== null) {
                $this->storeUpload($ctx, $id, $file, $fields['source']);
            }
            $this->applyAgentPickFromPayload($ctx, $id, $payload);
        } catch (\Throwable $e) {
            $this->factory->tenant('prompts', $ctx)->delete($id);
            $this->removeDir($this->paths->promptsDir($ctx->tenantId(), $id));
            throw $e;
        }
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, ?UploadedFile $file = null): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $old = $this->require($ctx, $id);
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['Name is required']]);
        }
        $this->assertNameAvailable($ctx, $name, $id);
        $this->factory->tenant('prompts', $ctx)->update($id, [
            'name' => $name,
            'description' => array_key_exists('description', $payload)
                ? trim((string) $payload['description'])
                : (string) ($old['description'] ?? ''),
        ]);
        if ($file !== null) {
            $this->storeUpload($ctx, $id, $file, $this->resolveSource($payload, true));
        }
        $this->applyAgentPickFromPayload($ctx, $id, $payload);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id));
    }

    public function delete(string $id): void
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $row = $this->require($ctx, $id);
        if (!empty($row['agent_pick'])) {
            throw new ValidationException(['prompt' => ['Agents can pick this audio. Turn that off first.']]);
        }
        foreach ($this->factory->tenant('announcements', $ctx)->where(['prompt_id' => $id]) as $_) {
            throw new ValidationException(['prompt' => ['in_use_by_announcement']]);
        }
        foreach ($this->factory->tenant('answer_greetings', $ctx)->where(['prompt_id' => $id]) as $used) {
            $label = trim((string) ($used['name'] ?? ''));
            throw new ValidationException([
                'prompt' => ['Used by answer greeting ' . ($label !== '' ? $label : (string) $used['id'])],
            ]);
        }
        $dir = $this->paths->promptsDir($ctx->tenantId(), $id);
        $this->factory->tenant('prompts', $ctx)->delete($id);
        $this->removeDir($dir);
        $this->apply->markPending();
    }

    /** @return array{path: string, mime: string, filename: string} */
    public function stream(string $id): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();
        $row = $this->require($ctx, $id);
        $filename = (string) ($row['filename'] ?? 'prompt.wav');
        $dir = $this->paths->promptsDir($ctx->tenantId(), $id);
        $path = $this->paths->assertUnder($dir, $dir . '/' . basename($filename));
        if (!is_file($path)) {
            throw new NotFoundException('Prompt audio not found');
        }

        return [
            'path' => $path,
            'mime' => 'audio/wav',
            'filename' => $filename,
        ];
    }

    public function playbackPath(TenantContext $context, string $promptId): ?string
    {
        $row = $this->factory->tenant('prompts', $context)->find($promptId);
        if ($row === null || (string) ($row['status'] ?? '') !== 'ready') {
            return null;
        }
        $filename = (string) ($row['filename'] ?? 'prompt.wav');
        $dir = $this->paths->promptsDir($context->tenantId(), $promptId);
        $path = $dir . '/' . basename($filename);
        if (!is_file($path)) {
            return null;
        }
        $this->paths->allowAsteriskPlayback($path);
        // Asterisk Playback takes path without extension when using default formats.
        return preg_replace('/\.(wav|ulaw|alaw|gsm|sln)$/i', '', $path) ?? $path;
    }

    public function listReady(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('prompts', $context)->filter([['status', '=', 'ready']], 'name') as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'status' => (string) $row['status'],
            ];
        }

        return $out;
    }

    public function exists(TenantContext $context, string $promptId): bool
    {
        $row = $this->factory->tenant('prompts', $context)->find($promptId);

        return $row !== null && (string) ($row['status'] ?? '') === 'ready';
    }

    private function assertNameAvailable(TenantContext $ctx, string $name, ?string $exceptId = null): void
    {
        foreach ($this->factory->tenant('prompts', $ctx)->where(['name' => $name]) as $row) {
            if ($exceptId !== null && (string) ($row['id'] ?? '') === $exceptId) {
                continue;
            }
            throw new ValidationException(['name' => ['That name is already used']]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveSource(array $payload, bool $hasFile): string
    {
        $source = strtolower(trim((string) ($payload['source'] ?? '')));
        if (in_array($source, ['upload', 'browser', 'record', 'phone', 'tts'], true)) {
            return $source;
        }

        return $hasFile ? 'upload' : 'upload';
    }

    private function storeUpload(TenantContext $ctx, string $id, UploadedFile $file, string $source = 'upload'): void
    {
        if (!$file->isValid()) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: 'wav');
        $this->convert->assertAllowedExtension($ext);
        $dir = $this->paths->ensureDir($this->paths->promptsDir($ctx->tenantId(), $id));
        $uploadName = 'upload.' . $ext;
        $file->move($dir, $uploadName);
        $src = $dir . '/' . $uploadName;
        $filename = 'prompt.wav';
        $target = $dir . '/' . $filename;
        $tmp = $dir . '/prompt.tmp.wav';
        if (is_file($tmp)) {
            @unlink($tmp);
        }
        $meta = $this->convert->toWav($src, $tmp);
        if ($src !== $tmp && is_file($src)) {
            @unlink($src);
        }
        if (!is_file($tmp)) {
            throw new ValidationException(['file' => ['Could not store the audio file']]);
        }
        $ms = $this->convert->wavDurationMs($tmp);
        if ($ms === null) {
            @unlink($tmp);
            throw new ValidationException(['file' => ['Could not store the audio file']]);
        }
        try {
            $this->assertGreetingDuration($ctx, $id, $ms);
        } catch (ValidationException $e) {
            @unlink($tmp);
            throw $e;
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new ValidationException(['file' => ['Could not store the audio file']]);
        }
        $this->paths->dropPlaybackSidecars($target);
        $this->paths->allowAsteriskPlayback($target);
        $bytes = (int) ($meta['bytes'] ?? (filesize($target) ?: 0));
        $this->factory->tenant('prompts', $ctx)->update($id, [
            'status' => 'ready',
            'filename' => $filename,
            'bytes' => $bytes,
            'checksum' => hash_file('sha256', $target) ?: null,
            'formats_json' => json_encode(['wav' => $filename], JSON_THROW_ON_ERROR),
            'source' => $source,
            'duration_ms' => $ms,
        ]);
        $this->clearGreetingFailedAlertIfUsed($ctx, $id);
    }

    /** @return array{available: bool, voices: list<array{id: string, label: string, language: string, gender?: string}>} */
    public function ttsStatus(): array
    {
        $this->auth('sounds.read');
        $tenantId = $this->current->requireTenant()->tenantId();

        return [
            'available' => $this->speech->available($tenantId),
            'voices' => $this->speech->voices(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createFromTts(array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? ''));
        $text = trim((string) ($payload['text'] ?? ''));
        $voice = trim((string) ($payload['voice'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['Name is required']]);
        }
        $this->assertTtsText($text);
        $this->assertNameAvailable($ctx, $name);
        $id = $this->factory->tenant('prompts', $ctx)->insert([
            'name' => $name,
            'description' => trim((string) ($payload['description'] ?? '')),
            'status' => 'ready',
            'duration_ms' => null,
            'formats_json' => json_encode(['wav' => 'prompt.wav'], JSON_THROW_ON_ERROR),
            'source' => 'tts',
            'checksum' => null,
            'filename' => null,
            'bytes' => null,
            'tts_text' => $text,
        ]);
        try {
            $this->writeTtsWav($ctx, $id, $text, $voice);
        } catch (\Throwable $e) {
            $this->factory->tenant('prompts', $ctx)->delete($id);
            $this->removeDir($this->paths->promptsDir($ctx->tenantId(), $id));
            if ($e instanceof ValidationException) {
                throw $e;
            }
            throw new ValidationException(['tts' => ['Speech could not be made. Try again or record it.']]);
        }
        if (array_key_exists('agent_pick', $payload) && $this->asBool($payload['agent_pick'])) {
            $fresh = $this->require($ctx, $id);
            $this->assertAgentPickAllowed($fresh);
            $this->factory->tenant('prompts', $ctx)->update($id, ['agent_pick' => true]);
        }
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function regenerateTts(string $id, array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $text = trim((string) ($payload['text'] ?? ''));
        $voice = trim((string) ($payload['voice'] ?? ''));
        $this->assertTtsText($text);
        try {
            $this->writeTtsWav($ctx, $id, $text, $voice);
        } catch (\Throwable $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }
            throw new ValidationException(['tts' => ['Speech could not be made. Try again or record it.']]);
        }
        $ttsFields = [
            'tts_text' => $text,
            'source' => 'tts',
        ];
        if (array_key_exists('agent_pick', $payload)) {
            $want = $this->asBool($payload['agent_pick']);
            if ($want) {
                $this->assertAgentPickAllowed($this->require($ctx, $id));
            }
            $ttsFields['agent_pick'] = $want;
        }
        $this->factory->tenant('prompts', $ctx)->update($id, $ttsFields);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id));
    }

    public function durationMs(TenantContext $context, string $promptId): ?int
    {
        $row = $this->factory->tenant('prompts', $context)->find($promptId);
        if ($row === null) {
            return null;
        }
        if ($row['duration_ms'] === null || $row['duration_ms'] === '') {
            return null;
        }

        return (int) $row['duration_ms'];
    }

    private function writeTtsWav(TenantContext $ctx, string $id, string $text, string $voice): void
    {
        if (!$this->speech->available($ctx->tenantId())) {
            throw new ValidationException(['tts' => ['Text to speech is not turned on for this organization. A platform administrator can turn on Captain AI for it.']]);
        }
        $dir = $this->paths->ensureDir($this->paths->promptsDir($ctx->tenantId(), $id));
        $target = $dir . '/prompt.wav';
        $tmp = $dir . '/prompt.tmp.wav';
        if (is_file($tmp)) {
            @unlink($tmp);
        }
        $ok = $this->speech->synthesize($ctx->tenantId(), $text, $voice, $tmp);
        if (!$ok || !is_file($tmp)) {
            @unlink($tmp);
            throw new ValidationException(['tts' => ['Speech could not be made. Try again or record it.']]);
        }
        $ms = $this->convert->wavDurationMs($tmp);
        if ($ms === null) {
            @unlink($tmp);
            throw new ValidationException(['tts' => ['Speech could not be made. Try again or record it.']]);
        }
        try {
            $this->assertGreetingDuration($ctx, $id, $ms);
        } catch (ValidationException $e) {
            @unlink($tmp);
            throw $e;
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new ValidationException(['tts' => ['Speech could not be made. Try again or record it.']]);
        }
        $this->paths->dropPlaybackSidecars($target);
        $this->paths->allowAsteriskPlayback($target);
        $bytes = filesize($target) ?: 0;
        $this->factory->tenant('prompts', $ctx)->update($id, [
            'status' => 'ready',
            'filename' => 'prompt.wav',
            'bytes' => $bytes,
            'checksum' => hash_file('sha256', $target) ?: null,
            'formats_json' => json_encode(['wav' => 'prompt.wav'], JSON_THROW_ON_ERROR),
            'source' => 'tts',
            'duration_ms' => $ms,
            'tts_text' => $text,
        ]);
        $this->clearGreetingFailedAlertIfUsed($ctx, $id);
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('prompts', $ctx)->find($id)
            ?? throw new NotFoundException('Prompt not found');
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row): array
    {
        unset($row['tenant_id']);
        $formats = $row['formats_json'] ?? null;
        if (is_string($formats)) {
            $decoded = json_decode($formats, true);
            $formats = is_array($decoded) ? $decoded : null;
        }
        $row['formats_json'] = is_array($formats) ? $formats : null;
        $row['stream_url'] = '/api/v1/prompts/' . $row['id'] . '/stream';
        $row['has_audio'] = !empty($row['filename']);
        $row['agent_pick'] = !empty($row['agent_pick']);

        return $row;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function clearGreetingFailedAlertIfUsed(TenantContext $ctx, string $promptId): void
    {
        if ($this->greetingUsingPrompt($ctx, $promptId) === null) {
            return;
        }
        $this->notifications->dismissByDedupeKey(AnswerGreetingEventConsumer::failDedupeKey($ctx->tenantId()));
    }

    private function greetingUsingPrompt(TenantContext $ctx, string $promptId): ?string
    {
        foreach ($this->factory->tenant('answer_greetings', $ctx)->where(['prompt_id' => $promptId]) as $used) {
            $label = trim((string) ($used['name'] ?? ''));

            return $label !== '' ? $label : (string) $used['id'];
        }

        return null;
    }

    private function assertGreetingDuration(TenantContext $ctx, string $promptId, int $ms): void
    {
        if ($ms <= AnswerGreetingMatcher::MAX_DURATION_MS) {
            return;
        }
        $name = $this->greetingUsingPrompt($ctx, $promptId);
        if ($name !== null) {
            throw new ValidationException([
                'prompt' => ['Used by answer greeting ' . $name . '; keep it under 15 seconds'],
            ]);
        }
        $row = $this->factory->tenant('prompts', $ctx)->find($promptId);
        if ($row !== null && !empty($row['agent_pick'])) {
            throw new ValidationException(['prompt' => ['Keep it under 15 seconds so agents can pick it']]);
        }
    }

    /** @param array<string, mixed> $row */
    private function assertAgentPickAllowed(array $row): void
    {
        $status = (string) ($row['status'] ?? '');
        $ms = isset($row['duration_ms']) && $row['duration_ms'] !== null && $row['duration_ms'] !== ''
            ? (int) $row['duration_ms']
            : 0;
        if ($status !== 'ready' || $ms <= 0 || $ms > AnswerGreetingMatcher::MAX_DURATION_MS) {
            throw new ValidationException(['agent_pick' => ['Keep it under 15 seconds so agents can pick it']]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyAgentPickFromPayload(TenantContext $ctx, string $id, array $payload): void
    {
        if (!array_key_exists('agent_pick', $payload)) {
            return;
        }
        $want = $this->asBool($payload['agent_pick']);
        if ($want) {
            $this->assertAgentPickAllowed($this->require($ctx, $id));
        }
        $this->factory->tenant('prompts', $ctx)->update($id, ['agent_pick' => $want]);
    }

    /** @param array<string, mixed> $row */
    private function promptFileExists(TenantContext $ctx, array $row): bool
    {
        $id = (string) ($row['id'] ?? '');
        $filename = (string) ($row['filename'] ?? 'prompt.wav');
        if ($id === '' || $filename === '') {
            return false;
        }
        $dir = $this->paths->promptsDir($ctx->tenantId(), $id);
        $path = $dir . '/' . basename($filename);

        return is_file($path);
    }

    private function asBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        $s = strtolower(trim((string) $value));

        return in_array($s, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Portal Phone list. Logged-in tenant user; no sounds.* permission.
     *
     * @return list<array{id: string, name: string, duration_ms: int}>
     */
    public function portalAnnouncements(): array
    {
        $this->session->requireIdentity();
        $ctx = $this->current->requireTenant();

        return $this->agentPickItems($ctx);
    }

    /** @return array{path: string, mime: string, filename: string} */
    public function portalAnnouncementAudio(string $id): array
    {
        $this->session->requireIdentity();
        $ctx = $this->current->requireTenant();
        foreach ($this->agentPickItems($ctx) as $item) {
            if ($item['id'] === $id) {
                $row = $this->require($ctx, $id);
                $filename = (string) ($row['filename'] ?? 'prompt.wav');
                $dir = $this->paths->promptsDir($ctx->tenantId(), $id);
                $path = $this->paths->assertUnder($dir, $dir . '/' . basename($filename));
                if (!is_file($path)) {
                    throw new NotFoundException('Prompt audio not found');
                }

                return [
                    'path' => $path,
                    'mime' => 'audio/wav',
                    'filename' => $filename,
                ];
            }
        }

        throw new NotFoundException('Prompt not found');
    }

    /**
     * @return list<array{id: string, name: string, duration_ms: int}>
     */
    public function agentPickItems(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant('prompts', $ctx)->filter([['status', '=', 'ready']], 'name') as $row) {
            if (empty($row['agent_pick'])) {
                continue;
            }
            $ms = (int) ($row['duration_ms'] ?? 0);
            if ($ms <= 0 || $ms > AnswerGreetingMatcher::MAX_DURATION_MS) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id === '' || !$this->promptFileExists($ctx, $row)) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'duration_ms' => $ms,
            ];
        }

        return $out;
    }

    private function assertTtsText(string $text): void
    {
        $n = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($n < 1) {
            throw new ValidationException(['text' => ['Enter some text']]);
        }
        if ($n > 500) {
            throw new ValidationException(['text' => ['Keep it under 500 characters']]);
        }
    }

    private function auth(string $permission): void
    {
        $identity = $this->session->requireIdentity();
        $alts = match ($permission) {
            'sounds.read' => ['sounds.read', 'prompts.read', 'announcements.read'],
            'sounds.write', 'sounds.admin' => ['sounds.write', 'sounds.admin', 'prompts.write', 'prompts.admin', 'announcements.write'],
            default => [$permission],
        };
        foreach ($alts as $alt) {
            if ($this->authorizer->can($identity, $alt)) {
                return;
            }
        }
        $this->authorizer->authorize($identity, $permission);
    }
}
