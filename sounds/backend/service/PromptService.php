<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\MediaConvert;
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
            throw new ValidationException(['name' => ['required']]);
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
            throw new ValidationException(['name' => ['required']]);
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
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id));
    }

    public function delete(string $id): void
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        foreach ($this->factory->tenant('announcements', $ctx)->where(['prompt_id' => $id]) as $_) {
            throw new ValidationException(['prompt' => ['in_use_by_announcement']]);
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
            throw new ValidationException(['name' => ['unique']]);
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
        $meta = $this->convert->toWav($src, $target);
        if ($src !== $target && is_file($src)) {
            @unlink($src);
        }
        if (!is_file($target)) {
            throw new ValidationException(['file' => ['store_failed']]);
        }
        $this->paths->allowAsteriskPlayback($target);
        $bytes = (int) ($meta['bytes'] ?? (filesize($target) ?: 0));
        $this->factory->tenant('prompts', $ctx)->update($id, [
            'status' => 'ready',
            'filename' => $filename,
            'bytes' => $bytes,
            'checksum' => hash_file('sha256', $target) ?: null,
            'formats_json' => json_encode(['wav' => $filename], JSON_THROW_ON_ERROR),
            'source' => $source,
        ]);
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
