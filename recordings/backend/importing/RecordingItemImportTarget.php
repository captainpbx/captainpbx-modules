<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Importing;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\SecretBox;

final class RecordingItemImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly TenantMediaPaths $paths,
        private readonly MediaConvert $convert,
        private readonly SecretBox $secrets,
    ) {
    }

    public function kind(): string
    {
        return 'recording_item';
    }

    public function dependsOn(): array
    {
        return ['cdr_record'];
    }

    public function naturalKey(array $record): string
    {
        return 'rec:' . trim((string) ($record['uniqueid'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $uniqueid = substr($naturalKey, 4);
            foreach ($this->factory->tenant('recordings_items', $tenant)->where(['uniqueid' => $uniqueid]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode): ImportOutcome {
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $uniqueid = substr(trim((string) ($record['uniqueid'] ?? '')), 0, 80);
            $linked = substr(trim((string) ($record['linkedid'] ?? $uniqueid)), 0, 80);
            $cdr = $this->cdr($tenant, $linked, (string) ($record['cdr_uniqueid'] ?? ''));
            $storedLinked = $cdr !== null ? (string) $cdr['linkedid'] : $linked;
            $encrypt = $this->encrypts($tenant);
            $stored = $this->store($tenant->tenantId(), (string) ($record['audio_path'] ?? ''), $storedLinked, $encrypt);
            $fields = [
                'linkedid' => substr($storedLinked, 0, 80),
                'uniqueid' => $uniqueid,
                'cdr_record_id' => $cdr['id'] ?? null,
                'relative_path' => $stored['rel'],
                'bytes' => $stored['bytes'],
                'duration_ms' => $stored['ms'] > 0 ? $stored['ms'] : (int) ($cdr['billsec'] ?? 0) * 1000,
                'location' => 'local',
                'status' => 'ready',
                'legal_hold' => 0,
                'encrypted' => $encrypt ? 1 : 0,
                'transcript_status' => 'none',
                'cloud_key' => null,
            ];
            if ($cdr !== null) {
                $this->factory->tenant('cdr_records', $tenant)->update($cdr['id'], [
                    'recording_uniqueid' => $uniqueid,
                    'recording_relative' => $stored['rel'],
                ]);
            }
            if ($existing === null) {
                return new ImportOutcome(ImportOutcome::CREATED, $this->factory->tenant('recordings_items', $tenant)->insert($fields));
            }
            $this->factory->tenant('recordings_items', $tenant)->update($existing->id, $fields);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, fn (): array => $this->factory->tenant('recordings_items', $tenant)->find($id) ?? []);
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            unset($snapshot['id'], $snapshot['tenant_id'], $snapshot['created_at'], $snapshot['updated_at']);
            $this->factory->tenant('recordings_items', $tenant)->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('recordings_items', $tenant)->find($id);
            if ($row === null) {
                return;
            }
            $full = $this->paths->recordingsDir($tenant->tenantId()) . '/' . ltrim((string) ($row['relative_path'] ?? ''), '/');
            if (is_file($full)) {
                @unlink($full);
            }
            $cdrId = (string) ($row['cdr_record_id'] ?? '');
            if ($cdrId !== '') {
                $cdr = $this->factory->tenant('cdr_records', $tenant)->find($cdrId);
                if ($cdr !== null) {
                    $this->factory->tenant('cdr_records', $tenant)->update($cdrId, [
                        'recording_uniqueid' => null,
                        'recording_relative' => null,
                    ]);
                }
            }
            $this->factory->tenant('recordings_items', $tenant)->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
    }

    /**
     * @return array{id: string, linkedid: string, billsec: int}|null
     */
    private function cdr(TenantContext $tenant, string $linkedid, string $uniqueid): ?array
    {
        $want = [];
        if ($linkedid !== '') {
            $want[] = ['linkedid' => $linkedid];
        }
        if ($uniqueid !== '' && $uniqueid !== $linkedid) {
            $want[] = ['uniqueid' => $uniqueid];
            $want[] = ['linkedid' => $uniqueid];
        }
        foreach ($want as $where) {
            foreach ($this->factory->tenant('cdr_records', $tenant)->where($where) as $row) {
                return [
                    'id' => (string) $row['id'],
                    'linkedid' => (string) $row['linkedid'],
                    'billsec' => (int) ($row['billsec'] ?? 0),
                ];
            }
        }

        return null;
    }

    private function encrypts(TenantContext $tenant): bool
    {
        foreach ($this->factory->tenant('recordings_settings', $tenant)->all() as $row) {
            return (int) ($row['encrypt_at_rest'] ?? 0) === 1;
        }

        return false;
    }

    /**
     * @return array{rel: string, bytes: int, ms: int}
     */
    private function store(string $tenantId, string $src, string $linkedid, bool $encrypt): array
    {
        if ($src === '' || !is_file($src)) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $linkedid) ?? $linkedid;
        $rel = 'import/' . $safe . '.wav';
        $dir = $this->paths->ensureDir($this->paths->recordingsDir($tenantId) . '/import');
        $dest = $dir . '/' . $safe . '.wav';
        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
        $ms = 0;
        if ($ext === 'wav') {
            $ms = $this->wavMs($src);
            if (!@copy($src, $dest)) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
        } else {
            $tmp = $dir . '/' . $safe . '.src.' . $ext;
            if (!@copy($src, $tmp)) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
            $this->convert->toWav($tmp, $dest);
            @unlink($tmp);
            $ms = $this->wavMs($dest);
        }
        if ($encrypt) {
            $plain = (string) file_get_contents($dest);
            if (file_put_contents($dest, $this->secrets->encrypt($plain)) === false) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
        }

        return [
            'rel' => $rel,
            'bytes' => (int) (@filesize($dest) ?: 0),
            'ms' => $ms,
        ];
    }

    private function wavMs(string $path): int
    {
        $hdr = (string) @file_get_contents($path, false, null, 0, 44);
        if (strlen($hdr) < 44 || !str_starts_with($hdr, 'RIFF')) {
            return 0;
        }
        $rate = unpack('V', substr($hdr, 28, 4));
        $bps = is_array($rate) ? (int) ($rate[1] ?? 0) : 0;
        $size = unpack('V', substr($hdr, 40, 4));
        $bytes = is_array($size) ? (int) ($size[1] ?? 0) : 0;
        if ($bps <= 0 || $bytes <= 0) {
            return 0;
        }

        return (int) round($bytes / $bps * 1000);
    }
}
