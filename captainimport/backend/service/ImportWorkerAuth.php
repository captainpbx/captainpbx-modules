<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\Modules\Auth\Service\AuthService;

final class ImportWorkerAuth
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly AuthService $auth,
        private readonly AuthSession $session,
        private readonly Authorizer $authorizer,
    ) {
    }

    public function bindApproved(TenantContext $hint, string $jobId, string $stepKey): TenantContext
    {
        $job = $this->factory->tenant('captainimport_jobs', $hint)->find($jobId);
        if ($job === null) {
            throw new NotFoundException('Import job not found');
        }
        $ctx = TenantContext::forTenant((string) ($job['tenant_id'] ?? $hint->tenantId()));
        $approvedBy = '';
        foreach ($this->factory->tenant('captainimport_steps', $ctx)->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            $approvedBy = (string) ($step['approved_by'] ?? '');
        }
        if ($approvedBy === '') {
            throw new AuthenticationException('This step has not been approved');
        }
        $identity = $this->auth->identityForUser($approvedBy, $ctx->tenantId());
        $this->authorizer->authorize($identity, 'captainimport.write');
        $this->session->establishRequest($identity, $ctx->tenantId());

        return $ctx;
    }
}
