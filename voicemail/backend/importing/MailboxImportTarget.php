<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Importing;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportExisting;
use CaptainPbx\CaptainCore\Importing\ImportIssue;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportOutcome;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\Modules\Voicemail\Service\MailboxService;

final class MailboxImportTarget implements ImportTarget
{
    public function __construct(
        private readonly MailboxService $mailboxes,
        private readonly RecordsFactory $factory,
        private readonly TenantWork $tenants,
        private readonly ApplyState $apply,
    ) {
    }

    public function kind(): string
    {
        return 'vm_mailbox';
    }

    public function dependsOn(): array
    {
        return ['extension'];
    }

    public function naturalKey(array $record): string
    {
        return 'mailbox:' . trim((string) ($record['extension_id'] ?? ''));
    }

    public function findExisting(TenantContext $tenant, string $naturalKey): ?ImportExisting
    {
        return $this->tenants->run($tenant, function () use ($tenant, $naturalKey): ?ImportExisting {
            $ext = preg_replace('/^mailbox:/', '', $naturalKey) ?? '';
            if ($ext === '') {
                return null;
            }
            foreach ($this->factory->tenant('vm_mailboxes', $tenant)->where(['extension_id' => $ext]) as $row) {
                if ((int) ($row['enabled'] ?? 0) !== 1) {
                    continue;
                }

                return new ImportExisting((string) $row['id'], $row);
            }

            return null;
        });
    }

    public function validate(TenantContext $tenant, array $record, ImportRefs $refs): array
    {
        $issues = [];
        if ($this->extensionId($record, $refs) === '') {
            $issues[] = new ImportIssue(ImportIssue::BLOCKER, 'missing_extension', 'extension_id');
        }

        return $issues;
    }

    public function upsert(TenantContext $tenant, array $record, ImportMode $mode, ImportRefs $refs): ImportOutcome
    {
        return $this->tenants->run($tenant, function () use ($tenant, $record, $mode, $refs): ImportOutcome {
            $record['extension_id'] = $this->extensionId($record, $refs);
            if ($mode === ImportMode::Skip) {
                $existing = $this->findExisting($tenant, $this->naturalKey($record));

                return new ImportOutcome(ImportOutcome::SKIPPED, $existing->id ?? '');
            }
            $existing = $this->findExisting($tenant, $this->naturalKey($record));
            if ($existing === null) {
                $created = $this->mailboxes->enable($record, false);

                return new ImportOutcome(ImportOutcome::CREATED, (string) $created['id']);
            }
            if ($mode === ImportMode::CreateOnly) {
                return new ImportOutcome(ImportOutcome::UNCHANGED, $existing->id);
            }
            $this->mailboxes->update($existing->id, $record, false);

            return new ImportOutcome(ImportOutcome::UPDATED, $existing->id);
        });
    }

    public function snapshot(TenantContext $tenant, string $id): array
    {
        return $this->tenants->run($tenant, function () use ($tenant, $id): array {
            return $this->factory->tenant('vm_mailboxes', $tenant)->find($id) ?? [];
        });
    }

    public function restore(TenantContext $tenant, string $id, array $snapshot): void
    {
        $this->tenants->run($tenant, function () use ($id, $snapshot): void {
            $this->mailboxes->update($id, [
                'enabled' => (int) ($snapshot['enabled'] ?? 1) === 1,
                'email_mode' => $snapshot['email_mode'] ?? 'off',
                'attach_format' => $snapshot['attach_format'] ?? 'wav',
            ], false);
        });
    }

    public function remove(TenantContext $tenant, string $id): void
    {
        $this->tenants->run($tenant, function () use ($id): void {
            $this->mailboxes->update($id, ['enabled' => false], false);
        });
    }

    public function finish(TenantContext $tenant): void
    {
        $this->apply->markPending();
    }

    /**
     * @param array<string, mixed> $record
     */
    private function extensionId(array $record, ImportRefs $refs): string
    {
        $id = trim((string) ($record['extension_id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        return (string) ($refs->get(trim((string) ($record['extension_ref'] ?? ''))) ?? '');
    }
}
