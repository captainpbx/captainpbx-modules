<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Jobs;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Engine\SpeechCache;
use CaptainPbx\Modules\CaptainRemind\Service\CaptainRemindSettingsService;

/** Keeps personal data no longer than each tenant's retention setting (default 90 days). */
final class CaptainRemindPurgeJobHandler implements JobHandler
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly CaptainRemindSettingsService $settings,
        private readonly OutreachDispatcher $dispatcher,
        private readonly SpeechCache $speech,
        private readonly Connection $connection,
        private readonly Clock $clock,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainremind-purge';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $reminders = 0;
        $attempts = 0;
        $clips = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $tenantId = (string) $tenant['id'];
            if (!$this->tenants->exists($tenantId)) {
                continue;
            }
            $ctx = TenantContext::forTenant($tenantId);
            try {
                $days = (int) $this->settings->get($ctx)['retention_days'];
                $before = $this->clock->now()->modify('-' . max(7, $days) . ' days')->format('Y-m-d H:i:s');
                $ids = array_map(
                    static fn (array $r): string => (string) $r['id'],
                    $this->connection->select('SELECT id FROM captainremind_reminders WHERE tenant_id = ? AND due_at < ? LIMIT 5000', [$ctx->tenantId(), $before]),
                );
                foreach (array_chunk($ids, 500) as $chunk) {
                    $place = implode(',', array_fill(0, count($chunk), '?'));
                    $this->connection->execute('DELETE FROM captainremind_touches WHERE tenant_id = ? AND reminder_id IN (' . $place . ')', [$ctx->tenantId(), ...$chunk]);
                    $this->connection->execute('DELETE FROM captainremind_reminders WHERE tenant_id = ? AND id IN (' . $place . ')', [$ctx->tenantId(), ...$chunk]);
                    $reminders += count($chunk);
                }
                $attempts += $this->dispatcher->purge($ctx, max(7, $days));
                $clips += $this->speech->prune($ctx, 30);
            } catch (\Throwable) {
                continue;
            }
        }

        return sprintf('reminders=%d attempts=%d clips=%d', $reminders, $attempts, $clips);
    }
}
