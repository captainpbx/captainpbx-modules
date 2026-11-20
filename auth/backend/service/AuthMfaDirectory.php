<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\MfaDirectory;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;

final class AuthMfaDirectory implements MfaDirectory
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly RecordsFactory $factory,
        private readonly UserIdentityDirectory $userIdentities,
    ) {
    }

    public function tenantSummary(string $tenantId): array
    {
        $policy = $this->mfa->policyForTenant($tenantId);
        $identityIds = [];
        foreach ($this->factory->tenant('users_user_tenants', TenantContext::forTenant($tenantId))->all() as $member) {
            $id = $this->userIdentities->identityIdForUser((string) $member['user_id']);
            if ($id !== null && $id !== '') {
                $identityIds[] = $id;
            }
        }
        $enrolledMap = $this->mfa->enrolledForIdentities($identityIds);
        $enrolled = 0;
        foreach ($enrolledMap as $on) {
            if ($on) {
                $enrolled++;
            }
        }
        $users = count($identityIds);

        return [
            'mode' => $policy['mode'],
            'surfaces' => $policy['surfaces'],
            'users' => $users,
            'enrolled' => $enrolled,
            'missing' => max(0, $users - $enrolled),
        ];
    }

    public function enrolledForIdentities(array $identityIds): array
    {
        return $this->mfa->enrolledForIdentities($identityIds);
    }
}
