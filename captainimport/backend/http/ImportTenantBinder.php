<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Http;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * A platform admin runs imports from the system view. Job routes always run inside the organization the import
 * created, even when the admin has a different organization selected.
 */
final class ImportTenantBinder implements EventSubscriberInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly AuthSession $session,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 3]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (preg_match('#^/api/v1/captainimport/(jobs|uploads)/([0-9A-HJKMNP-TV-Z]{26})#', $request->getPathInfo(), $match) !== 1) {
            return;
        }
        $identity = $this->session->identity();
        if ($identity === null || !$identity->isPlatformAdmin) {
            return;
        }
        try {
            $tenantId = $match[1] === 'jobs'
                ? $this->tenantOf('captainimport_jobs', $match[2])
                : $this->tenantOf('captainimport_uploads', $match[2]);
        } catch (Throwable) {
            return;
        }
        if ($tenantId === null) {
            return;
        }
        $request->attributes->set(CurrentTenant::ATTRIBUTE, TenantContext::forTenant($tenantId));
    }

    private function tenantOf(string $table, string $id): ?string
    {
        $row = $this->connection->selectOne('SELECT tenant_id FROM ' . $table . ' WHERE id = ?', [$id]);
        $tenantId = trim((string) ($row['tenant_id'] ?? ''));

        return $tenantId !== '' ? $tenantId : null;
    }
}
