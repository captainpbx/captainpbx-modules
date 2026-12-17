<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Core\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\AriClient;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CDR\Service\CdrService;
use CaptainPbx\Modules\Extensions\Service\ExtensionService;
use CaptainPbx\Modules\System\Service\HealthService;
use CaptainPbx\Modules\Tenants\Repository\TenantRepository;
use CaptainPbx\Modules\Tenants\Service\TenantService;
use Symfony\Component\HttpFoundation\RequestStack;

final class CoreService
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
        private readonly Connection $db,
        private readonly AmiClient $ami,
        private readonly AriClient $ari,
        private readonly EventManager $events,
        private readonly TenantService $tenants,
        private readonly TenantRepository $tenantRows,
        private readonly ExtensionService $extensions,
        private readonly CdrService $cdr,
        private readonly RequestStack $requests,
        private readonly HealthService $health,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /**
     * Enterprise operations dashboard payload.
     *
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'core.dashboard.read');

        $health = $this->health->collect();
        $cdr = ['calls' => 0, 'answered' => 0, 'day' => gmdate('Y-m-d')];
        $extensions = 0;
        $registered = 0;
        if ($this->current->context()->isTenant()) {
            $cdr = $this->cdr->todayCounts();
            $seats = $this->extensions->seats();
            $extensions = $seats['used'];
            $registered = 0;
        }

        $alerts = $this->notifications->recentAlertsForIdentity($identity, $this->current->context()->tenantIdOrNull(), 10);
        $warnings = [];
        foreach ($health['services'] as $svc) {
            if (($svc['status'] ?? '') === 'down' || ($svc['status'] ?? '') === 'degraded') {
                $warnings[] = [
                    'severity' => ($svc['status'] ?? '') === 'down' ? 'critical' : 'warning',
                    'title' => $svc['label'] . ' ' . $svc['status'],
                    'body' => $svc['detail'] ?? '',
                    'source' => 'health',
                ];
            }
        }
        if (($health['disk_used_pct'] ?? null) !== null && $health['disk_used_pct'] >= 85) {
            $warnings[] = [
                'severity' => $health['disk_used_pct'] >= 95 ? 'critical' : 'warning',
                'title' => 'Disk usage high',
                'body' => $health['disk_used_pct'] . '% used on /',
                'source' => 'health',
            ];
        }

        return [
            'overall' => $health['overall'],
            'generated_at' => gmdate('c'),
            'tenant' => $this->current->snapshot(),
            'services' => $health['services'],
            'processes' => $health['processes'],
            'resources' => $health['resources'],
            'telephony' => [
                'cdr_today' => $cdr,
                'extensions' => $extensions,
                'registered' => $registered,
                'unregistered' => max(0, $extensions - $registered),
            ],
            'alerts' => $alerts,
            'warnings' => $warnings,
            // Legacy flat fields (compat for older clients)
            'database' => $this->db->ping(),
            'ami' => $this->ami->ping(),
            'ari' => $this->ari->ping(),
            'cel_lag' => $this->events->lag(),
            'cdr_today' => $cdr,
            'extensions' => $extensions,
            'registered' => $registered,
        ];
    }

    /**
     * Demo data for the setup wizard: a Demo tenant with Alice and Bob on 1001 and 1002.
     * Created through the normal services, not a raw SQL seed.
     *
     * @return array<string, mixed>
     */
    public function setupDemo(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'core.setup.write');
        if ($this->tenantRows->findBySlug('demo') !== null) {
            $existing = $this->tenantRows->findBySlug('demo');

            return ['ok' => true, 'tenant' => $existing, 'created' => false];
        }
        $tenant = $this->tenants->create([
            'name' => 'Demo Tenant',
            'slug' => 'demo',
        ], false);
        $this->tenants->select((string) $tenant['id']);
        $request = $this->requests->getCurrentRequest();
        $request?->attributes->set(
            CurrentTenant::ATTRIBUTE,
            TenantContext::forTenant((string) $tenant['id']),
        );
        $e1001 = $this->extensions->create([
            'number' => '1001',
            'display_name' => 'Alice',
            'username' => 'alice',
            'password' => 'alice-password',
            'email' => 'alice@demo.test',
        ]);
        $e1002 = $this->extensions->create([
            'number' => '1002',
            'display_name' => 'Bob',
            'username' => 'bob',
            'password' => 'bob-password',
            'email' => 'bob@demo.test',
        ]);

        return [
            'ok' => true,
            'created' => true,
            'tenant' => $tenant,
            'users' => [$e1001['user'] ?? null, $e1002['user'] ?? null],
            'extensions' => [$e1001, $e1002],
            'devices' => [$e1001['device'] ?? null, $e1002['device'] ?? null],
        ];
    }
}
