<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Config;

use CaptainPbx\CaptainCore\Database\Audit\AuditSkipTables;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\DialNumberReservation;
use CaptainPbx\Modules\CaptainCode\Service\CodeService;

/**
 * Tells the rest of the system which numbers emergency codes use (so Extensions, Paging, Ring groups …
 * refuse them), and which tables keep their own permanent history instead of the audit log.
 */
final class CaptainCodeHooks implements DialNumberReservation, AuditSkipTables
{
    public function __construct(
        private readonly CodeService $codes,
    ) {
    }

    public function ownerOf(TenantContext $context, string $number): ?string
    {
        try {
            return $this->codes->ownerOf($context, $number);
        } catch (\Throwable) {
            return null;
        }
    }

    public function auditSkipTables(): array
    {
        return [
            'captaincode_incidents',
            'captaincode_incident_actions',
            'captaincode_incident_responses',
            'captaincode_incident_events',
            'captaincode_audio',
        ];
    }
}
