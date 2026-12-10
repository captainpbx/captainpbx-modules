<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Jobs;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Service\ReminderRunner;

/**
 * The scheduler starts this once a minute. It keeps working for most of that minute (every few
 * seconds) so a reminder due at 10:00:05 is not held back until 10:01.
 */
final class CaptainRemindTickJobHandler implements JobHandler
{
    private const PASSES = 10;
    private const PAUSE_SECONDS = 5;

    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ReminderRunner $runner,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainremind-tick';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $totals = ['queued' => 0, 'dialed' => 0, 'reaped' => 0, 'spawned' => 0, 'errors' => 0];
        $tenants = $this->tenants->activeTenants();
        for ($pass = 0; $pass < self::PASSES; $pass++) {
            $busy = false;
            foreach ($tenants as $tenant) {
                $tenantId = (string) $tenant['id'];
                if (!$this->tenants->exists($tenantId)) {
                    continue;
                }
                try {
                    $r = $this->runner->tick(TenantContext::forTenant($tenantId), $pass === 0);
                    foreach ($r as $k => $v) {
                        $totals[$k] += $v;
                    }
                    $busy = $busy || $r['queued'] > 0 || $r['dialed'] > 0;
                } catch (\Throwable) {
                    $totals['errors']++;
                }
            }
            if ($pass < self::PASSES - 1) {
                sleep(self::PAUSE_SECONDS);
            }
        }

        return sprintf(
            'queued=%d dialed=%d reaped=%d spawned=%d errors=%d',
            $totals['queued'],
            $totals['dialed'],
            $totals['reaped'],
            $totals['spawned'],
            $totals['errors'],
        );
    }
}
