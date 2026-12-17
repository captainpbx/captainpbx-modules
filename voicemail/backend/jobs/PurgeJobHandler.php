<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Jobs;

use CaptainPbx\Modules\Voicemail\Service\PhoneMailbox;
use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class PurgeJobHandler implements JobHandler
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly VoicemailStorage $storage,
        private readonly PhoneMailbox $phone,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'voicemail-purge';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $purged = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $tenantId = (string) $tenant['id'];
            foreach ($this->factory->tenant('vm_messages', $ctx)->all() as $row) {
                if ($row['deleted_at'] === null || $row['deleted_at'] === '') {
                    continue;
                }
                $deletedAt = strtotime((string) $row['deleted_at']) ?: 0;
                if ($deletedAt > time() - 3600) {
                    continue; // grace period 1h
                }
                try {
                    $path = $this->storage->absolutePath($tenantId, (string) $row['audio_relpath']);
                    if (is_file($path)) {
                        @unlink($path);
                    }
                } catch (\Throwable) {
                    // continue delete row
                }
                if (!$this->phone->remove($ctx, $row)) {
                    continue; // the row keeps the message from coming back; try again next hour
                }
                $this->factory->tenant('vm_messages', $ctx)->delete((string) $row['id']);
                ++$purged;
            }
        }

        return sprintf('purged=%d', $purged);
    }
}
