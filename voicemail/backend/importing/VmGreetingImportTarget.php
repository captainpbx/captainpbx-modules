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

final class VmGreetingImportTarget implements ImportTarget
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
        return 'vm_greeting';
    }

    public function dependsOn(): array
    {
        return ['vm_mailbox'];
    }

    public function naturalKey(array $record): string
    {
        return 'vmgreet:' . trim((string) ($record['mailbox'] ?? '')) . ':' . trim((string) ($record['slot'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $parts = explode(':', $naturalKey, 3);
            $box = $parts[1] ?? '';
            $slot = $parts[2] ?? '';
            $mailbox = $this->mailboxId($tenant, $box);
            if ($mailbox === null) {
                return null;
            }
            foreach ($this->factory->tenant('vm_greetings', $tenant)->where(['mailbox_id' => $mailbox, 'slot' => $slot]) as $row) {
                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $number = trim((string) ($record['mailbox'] ?? ''));
        // A mailbox that an earlier, saved import step creates counts too; it exists before greetings are written.
        if ($this->mailboxId($tenant, $number) === null && ($number === '' || $refs->get('mailbox:number:' . $number) === null)) {
            return [new ImportIssue(ImportIssue::BLOCKER, 'mailbox_not_imported', 'mailbox', [
                'mailbox' => (string) ($record['mailbox'] ?? ''),
            ])];
        }

        return [];
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode): ImportOutcome {
            $slot = trim((string) ($record['slot'] ?? ''));
            $mailbox = $this->mailboxRow($tenant, (string) ($record['mailbox'] ?? ''));
            $existing = $mailbox === null ? null : $this->findExisting($tenant, $this->naturalKey($record));
            if ($mode === ImportMode::Skip) {
                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            if ($mailbox === null || !in_array($slot, ['unavailable', 'busy', 'name', 'temporary'], true)) {
                throw new ValidationException(['mailbox' => ['mailbox_not_imported']]);
            }
            $stored = $this->store($tenant->tenantId(), $mailbox['extension_id'], (string) ($record['audio_path'] ?? ''), $slot);
            $fields = [
                'mailbox_id' => $mailbox['id'],
                'slot' => $slot,
                'bytes' => $stored['bytes'],
                'duration_ms' => $stored['ms'],
                'source' => 'import',
                'audio_relpath' => $stored['rel'],
            ];
            if ($existing === null) {
                return new ImportOutcome(ImportOutcome::CREATED, $this->factory->tenant('vm_greetings', $tenant)->insert($fields));
            }
            $this->factory->tenant('vm_greetings', $tenant)->update($existing->id, $fields);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, fn (): array => $this->factory->tenant('vm_greetings', $tenant)->find($id) ?? []);
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id, $snapshot): void {
            unset($snapshot['id'], $snapshot['tenant_id'], $snapshot['created_at'], $snapshot['updated_at']);
            $this->factory->tenant('vm_greetings', $tenant)->update($id, $snapshot);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $id): void {
            $row = $this->factory->tenant('vm_greetings', $tenant)->find($id);
            if ($row === null) {
                return;
            }
            $path = $this->storage->absolutePath($tenant->tenantId(), (string) ($row['audio_relpath'] ?? ''));
            if (is_file($path)) {
                @unlink($path);
            }
            $this->factory->tenant('vm_greetings', $tenant)->delete($id);
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->apply->markPending();
    }

    private function mailboxId(TenantContext $tenant, string $number): ?string
    {
        $row = $this->mailboxRow($tenant, $number);

        return $row['id'] ?? null;
    }

    /**
     * @return array{id: string, extension_id: string}|null
     */
    private function mailboxRow(TenantContext $tenant, string $number): ?array
    {
        $number = trim($number);
        if ($number === '') {
            return null;
        }
        $extId = '';
        foreach ($this->factory->tenant('extensions_extensions', $tenant)->where(['number' => $number]) as $row) {
            $extId = (string) $row['id'];
            break;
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
    private function store(string $tenantId, string $extensionId, string $src, string $slot): array
    {
        if ($src === '' || !is_file($src)) {
            throw new ValidationException(['file' => ['upload_failed']]);
        }
        $dir = $this->storage->ensureGreetingsDir($tenantId, $extensionId);
        $dest = $dir . '/' . $slot . '.wav';
        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
        if ($ext === 'gsm') {
            $tmp = $dir . '/' . $slot . '.src.gsm';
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
            'rel' => $extensionId . '/greetings/' . $slot . '.wav',
            'bytes' => $bytes,
            'ms' => 0,
        ];
    }
}
