<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Importing;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;

final class VmMessageImportTarget implements ImportTarget
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly VoicemailStorage $storage,
        private readonly MediaConvert $convert,
        private readonly ApplyState $apply,
    ) {
    }

    public function kind(): string
    {
        return 'vm_message';
    }

    public function dependsOn(): array
    {
        return ['vm_mailbox'];
    }

    public function naturalKey(array $record): string
    {
        $key = trim((string) ($record['source_id'] ?? ''));
        if ($key !== '') {
            return $key;
        }

        return 'vmmsg:' . trim((string) ($record['mailbox'] ?? '')) . ':' . trim((string) ($record['asterisk_msg'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $want = substr($naturalKey, 0, 64);
            foreach ($this->factory->tenant('vm_messages', $tenant)->where(['asterisk_msg' => $want]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if ($this->mailbox($tenant, $record, $refs) === null && !$this->comingWithImport($record, $refs)) {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'mailbox_not_imported', 'mailbox', [
                'mailbox' => (string) ($record['mailbox'] ?? ''),
            ]);
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $key = $this->naturalKey($record);
            $existing = $this->findExisting($tenant, $key);
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $box = $this->mailbox($tenant, $record, $refs);
            if ($box === null) {
                throw new ValidationException(['mailbox' => ['mailbox_not_imported']]);
            }
            $stored = $this->store($tenant->tenantId(), (string) $box['extension_id'], (string) ($record['audio_path'] ?? ''), $existing->id ?? $key);
            $fields = [
                'mailbox_id' => $box['id'],
                'caller_id' => substr((string) ($record['caller_id'] ?? ''), 0, 64),
                'caller_name' => substr((string) ($record['caller_name'] ?? ''), 0, 128),
                'duration_ms' => (int) ($record['duration_ms'] ?? $stored['ms']),
                'folder' => substr((string) ($record['folder'] ?? 'new'), 0, 16),
                'read_at' => $this->nullable((string) ($record['read_at'] ?? '')),
                'deleted_at' => null,
                'audio_relpath' => $stored['rel'],
                'bytes' => $stored['bytes'],
                'email_status' => 'imported',
                'email_attempts' => 0,
                'email_last_error' => null,
                'emailed_at' => null,
                'asset_id' => null,
                'transcript_id' => null,
                'transcript_status' => 'none',
                'received_at' => (string) ($record['received_at'] ?? gmdate('Y-m-d H:i:s')),
                'asterisk_msg' => substr($key, 0, 64),
            ];
            if ($existing === null) {
                $id = $this->factory->tenant('vm_messages', $tenant)->insert($fields);

                return new ImportOutcome(ImportOutcome::CREATED, $id);
            }
            $this->factory->tenant('vm_messages', $tenant)->update($existing->id, $fields);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, fn (): array => $this->factory->tenant('vm_messages', $tenant)->find($id) ?? []);
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            unset($snapshot['id'], $snapshot['tenant_id'], $snapshot['created_at'], $snapshot['updated_at']);
            $this->factory->tenant('vm_messages', $tenant)->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('vm_messages', $tenant)->find($id);
            if ($row !== null) {
                $path = $this->storage->absolutePath($tenant->tenantId(), (string) ($row['audio_relpath'] ?? ''));
                if (is_file($path)) {
                    @unlink($path);
                }
                $this->factory->tenant('vm_messages', $tenant)->delete($id);
            }
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->apply->markPending();
    }

    /**
     * The mailbox is not here yet but an earlier, saved import step creates it before messages are written.
     *
     * @param array<string, mixed> $record
     */
    private function comingWithImport(array $record, ImportRefs $refs): bool
    {
        $number = trim((string) ($record['mailbox'] ?? ''));

        return $number !== '' && $refs->get('mailbox:number:' . $number) !== null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{id: string, extension_id: string}|null
     */
    private function mailbox(TenantContext $tenant, array $record, ImportRefs $refs): ?array
    {
        $extId = trim((string) ($record['extension_id'] ?? ''));
        if ($extId === '') {
            $ref = trim((string) ($record['extension_ref'] ?? ''));
            $resolved = $refs->get($ref);
            if (is_string($resolved) && $resolved !== '' && $resolved !== 'pending') {
                $extId = $resolved;
            }
        }
        if ($extId === '') {
            $number = trim((string) ($record['mailbox'] ?? ''));
            if ($number !== '') {
                foreach ($this->factory->tenant('extensions_extensions', $tenant)->where(['number' => $number]) as $row) {
                    $extId = (string) $row['id'];
                    break;
                }
            }
        }
        if ($extId === '') {
            return null;
        }
        foreach ($this->factory->tenant('vm_mailboxes', $tenant)->where(['extension_id' => $extId]) as $row) {
            return ['id' => (string) $row['id'], 'extension_id' => $extId];
        }

        return null;
    }

    /**
     * @return array{rel: string, bytes: int, ms: int}
     */
    private function store(string $tenantId, string $extensionId, string $src, string $token): array
    {
        if ($src === '' || !is_file($src)) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $dir = $this->storage->ensureMessagesDir($tenantId, $extensionId);
        $name = substr(hash('sha256', $token), 0, 16) . '.wav';
        $dest = $dir . '/' . $name;
        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
        if ($ext === 'gsm') {
            $tmp = $dir . '/' . $name . '.src.gsm';
            if (!@copy($src, $tmp)) {
                throw new ValidationException(['file' => ['store_failed']]);
            }
            $converted = $this->convert->toWav($tmp, $dest);
            @unlink($tmp);
            $bytes = (int) $converted['bytes'];
        } elseif (!@copy($src, $dest)) {
            throw new ValidationException(['file' => ['store_failed']]);
        } else {
            $bytes = (int) (@filesize($dest) ?: 0);
        }

        return [
            'rel' => $extensionId . '/messages/' . $name,
            'bytes' => $bytes,
            'ms' => $this->wavMs($dest),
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

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
