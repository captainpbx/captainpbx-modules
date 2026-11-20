<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Service;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class MohService implements MohClassLookup
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TenantMediaPaths $paths,
        private readonly MediaConvert $convert,
        private readonly TransactionManager $tx,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('moh.read');

        return $this->listIn($this->current->requireTenant());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, ?UploadedFile $file = null): array
    {
        $this->auth('moh.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalize($payload, []);
        $id = $this->tx->run(function () use ($ctx, $fields): string {
            if (!empty($fields['is_default'])) {
                $this->clearDefault($ctx);
            }

            return $this->factory->tenant('moh_classes', $ctx)->insert($fields);
        });
        $dir = $this->paths->ensureDir($this->paths->mohDir($ctx->tenantId(), $id));
        $this->paths->allowAsteriskMohDir($dir);
        if ($file !== null) {
            $this->storeFile($ctx, $id, $file);
        }
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, ?UploadedFile $file = null): array
    {
        $this->auth('moh.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        $fields = $this->normalize($payload, $old);
        $this->tx->run(function () use ($ctx, $id, $fields): void {
            if (!empty($fields['is_default'])) {
                $this->clearDefault($ctx);
            }
            $this->factory->tenant('moh_classes', $ctx)->update($id, $fields);
        });
        if ($file !== null) {
            $this->storeFile($ctx, $id, $file);
        }
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('moh.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->tx->run(function () use ($ctx, $id): void {
            foreach ($this->factory->tenant('moh_files', $ctx)->where(['class_id' => $id]) as $file) {
                $this->factory->tenant('moh_files', $ctx)->delete((string) $file['id']);
            }
            $this->factory->tenant('moh_classes', $ctx)->delete($id);
        });
        $this->removeDir($this->paths->mohDir($ctx->tenantId(), $id));
        $this->apply->markPending();
    }

    /** @return array<string, mixed> */
    public function uploadFile(string $classId, UploadedFile $file): array
    {
        $this->auth('moh.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $classId);
        $this->storeFile($ctx, $classId, $file);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $classId), $ctx);
    }

    public function deleteFile(string $classId, string $fileId): void
    {
        $this->auth('moh.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $classId);
        $row = $this->factory->tenant('moh_files', $ctx)->find($fileId);
        if ($row === null || (string) ($row['class_id'] ?? '') !== $classId) {
            throw new NotFoundException('MOH file not found');
        }
        $dir = $this->paths->mohDir($ctx->tenantId(), $classId);
        $path = $dir . '/' . basename((string) $row['filename']);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->factory->tenant('moh_files', $ctx)->delete($fileId);
        $this->apply->markPending();
    }

    /** @return list<array{tenant_slug: string, context: TenantContext, classes: list<array<string, mixed>>}> */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $classes = $this->listIn($ctx);
            foreach ($classes as $class) {
                $this->openMohForAsterisk((string) ($class['directory'] ?? ''));
            }
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'classes' => $classes,
            ];
        }

        return $out;
    }

    public function asteriskClassName(TenantContext $context, string $classId): ?string
    {
        $row = $this->factory->tenant('moh_classes', $context)->find($classId);
        if ($row === null || empty($row['enabled'])) {
            return null;
        }
        $slug = $this->tenants->slug($context->tenantId());
        if (!$slug) {
            return null;
        }

        return EndpointName::mohClass($slug, $classId);
    }

    public function listClasses(TenantContext $context): array
    {
        $out = [];
        foreach ($this->listIn($context) as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'asterisk_class' => (string) $row['asterisk_class'],
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        return array_map(
            fn (array $r): array => $this->hydrate($r, $ctx),
            $this->factory->tenant('moh_classes', $ctx)->filter([], 'name'),
        );
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('moh_classes', $ctx)->find($id)
            ?? throw new NotFoundException('MOH class not found');
    }

    private function storeFile(TenantContext $ctx, string $classId, UploadedFile $file): void
    {
        if (!$file->isValid()) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: 'wav');
        $this->convert->assertAllowedExtension($ext);
        $base = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'track';
        $safe = $base . '.wav';
        $dir = $this->paths->ensureDir($this->paths->mohDir($ctx->tenantId(), $classId));
        $target = $dir . '/' . $safe;
        if (is_file($target)) {
            $safe = $base . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.wav';
            $target = $dir . '/' . $safe;
        }
        $uploadName = 'upload-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
        $file->move($dir, $uploadName);
        $src = $dir . '/' . $uploadName;
        $meta = $this->convert->toWav($src, $target);
        if ($src !== $target && is_file($src)) {
            @unlink($src);
        }
        $path = $target;
        if (!is_file($path)) {
            throw new ValidationException(['file' => ['store_failed']]);
        }
        $this->paths->allowAsteriskMohDir($dir);
        $count = count($this->factory->tenant('moh_files', $ctx)->where(['class_id' => $classId]));
        $this->factory->tenant('moh_files', $ctx)->insert([
            'class_id' => $classId,
            'filename' => $safe,
            'bytes' => (int) ($meta['bytes'] ?? (filesize($path) ?: 0)),
            'sort_order' => $count,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function normalize(array $payload, array $old): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $key = trim((string) ($payload['class_key'] ?? $old['class_key'] ?? ''));
        if ($key === '') {
            $key = preg_replace('/[^a-z0-9-]+/', '-', strtolower($name)) ?: 'default';
            $key = trim($key, '-') ?: 'default';
        }
        if (preg_match('/^[a-z0-9-]{1,64}$/', $key) !== 1) {
            throw new ValidationException(['class_key' => ['invalid']]);
        }
        $sortRaw = (string) ($payload['sort'] ?? $old['sort'] ?? 'alpha');
        if ($sortRaw === 'shuffle') {
            $sortRaw = 'random';
        }

        return [
            'name' => $name,
            'class_key' => $key,
            'sort' => in_array($sortRaw, ['alpha', 'random'], true) ? $sortRaw : 'alpha',
            'mode' => 'files',
            'is_default' => $this->boolFrom(
                array_key_exists('is_default', $payload) ? $payload['is_default'] : ($old['is_default'] ?? false),
            ) ? 1 : 0,
            'enabled' => $this->boolFrom(
                array_key_exists('enabled', $payload) ? $payload['enabled'] : ($old['enabled'] ?? true),
            ) ? 1 : 0,
            'notes' => trim((string) ($payload['notes'] ?? $old['notes'] ?? '')),
        ];
    }

    private function boolFrom(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) === 1;
        }
        $s = strtolower(trim((string) $value));

        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['enabled'] = !empty($row['enabled']);
        $row['is_default'] = !empty($row['is_default']);
        $slug = $this->tenants->slug($ctx->tenantId()) ?: 'tenant';
        $row['asterisk_class'] = EndpointName::mohClass($slug, (string) $row['id']);
        $files = $this->factory->tenant('moh_files', $ctx)->filter([['class_id', '=', $row['id']]], 'sort_order');
        $row['files'] = array_map(static fn (array $f): array => [
            'id' => (string) $f['id'],
            'filename' => (string) $f['filename'],
            'bytes' => $f['bytes'] !== null ? (int) $f['bytes'] : null,
        ], $files);
        $row['directory'] = $this->paths->mohDir($ctx->tenantId(), (string) $row['id']);

        return $row;
    }

    private function openMohForAsterisk(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $this->paths->allowAsteriskMohDir($dir);
    }

    private function clearDefault(TenantContext $ctx): void
    {
        foreach ($this->factory->tenant('moh_classes', $ctx)->where(['is_default' => 1]) as $row) {
            $this->factory->tenant('moh_classes', $ctx)->update((string) $row['id'], ['is_default' => 0]);
        }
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
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
