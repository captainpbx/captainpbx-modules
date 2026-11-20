<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Jobs;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Jobs\JobHandler;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainConnect\Service\DeliveryRunner;
use CaptainPbx\Modules\CaptainConnect\Service\StreamService;

/**
 * Runs once a minute and keeps sending for about 55 seconds, so webhooks go out within a second
 * or two of the call event.
 */
final class ConnectDeliverJobHandler implements JobHandler
{
    public const PASS_SECONDS = 55;

    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ModuleManager $modules,
        private readonly DeliveryRunner $runner,
        private readonly StreamService $streams,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'captainconnect-deliver';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        if (!$this->modules->isEnabled('captainconnect')) {
            return 'module off';
        }
        $sent = 0;
        $failed = 0;
        $records = 0;
        $errors = 0;
        $stop = time() + self::PASS_SECONDS;
        $first = true;
        do {
            try {
                $this->streams->drainBridgeEvents();
            } catch (\Throwable) {
                ++$errors;
            }
            foreach ($this->tenants->activeTenants() as $t) {
                $ctx = TenantContext::forTenant((string) $t['id']);
                try {
                    $records += $this->runner->callRecords($ctx);
                    $r = $this->runner->deliver($ctx);
                    $sent += $r['sent'];
                    $failed += $r['failed'];
                    if ($first) {
                        $this->runner->cleanUp($ctx);
                        $this->streams->expireStale($ctx);
                    }
                } catch (\Throwable) {
                    ++$errors;
                }
            }
            $first = false;
            usleep(1_000_000);
        } while (time() < $stop);

        return sprintf('sent=%d failed=%d call_records=%d errors=%d', $sent, $failed, $records, $errors);
    }
}
