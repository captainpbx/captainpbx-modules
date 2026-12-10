<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

trait ClaimsStep
{
    public function claimStep(TenantContext $ctx, string $jobId, string $stepKey): bool
    {
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => $stepKey]) as $step) {
            return $steps->transition((string) $step['id'], 'queued', 'running');
        }

        return false;
    }
}
