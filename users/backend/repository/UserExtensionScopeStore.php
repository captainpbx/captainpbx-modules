<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Repository;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AccountDirectory;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;

final class UserExtensionScopeStore implements UserExtensionScope
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly AccountDirectory $accounts,
        private readonly CurrentTenant $current,
        private readonly ExtensionLookup $extensions,
        private readonly TenantAccessList $memberships,
    ) {
    }

    public function linkedExtensionIds(string $userId): array
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant() || $userId === '') {
            return [];
        }
        $ids = [];
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $userId]) as $link) {
            $ids[] = (string) $link['extension_id'];
        }

        return array_values(array_unique($ids));
    }

    public function assertOwnsExtension(string $userId, string $extensionId): void
    {
        if ($extensionId === '' || !in_array($extensionId, $this->linkedExtensionIds($userId), true)) {
            throw new AccessDeniedException('extensions.self.write');
        }
    }

    public function resolveOwnerLogin(string $tenantId, string $extensionNumber): ?array
    {
        $extensionId = $this->extensions->idByNumber($tenantId, $extensionNumber);
        if ($extensionId === null) {
            return null;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $ownerId = null;
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $link) {
            if ((string) $link['relation'] === 'owner') {
                $ownerId = (string) $link['user_id'];
                break;
            }
        }
        if ($ownerId === null) {
            return null;
        }
        $identityRows = $this->factory->global('users_user_identities')->where(['user_id' => $ownerId]);
        if ($identityRows === []) {
            return null;
        }
        $account = $this->accounts->find((string) $identityRows[0]['identity_id']);
        if ($account === null) {
            return null;
        }
        $login = trim((string) $account['username']);
        if ($login === '') {
            return null;
        }

        return [
            'login' => $login,
            'user_id' => $ownerId,
            'extension_id' => $extensionId,
        ];
    }

    public function ownNumbers(string $userId): array
    {
        $nums = [];
        foreach ($this->linkedExtensionIds($userId) as $id) {
            $ext = $this->extensions->findInCurrentTenant($id);
            if ($ext !== null) {
                $nums[] = (string) $ext['number'];
            }
        }

        return array_values(array_unique($nums));
    }

    public function membershipCount(string $userId): int
    {
        return count($this->memberships->tenantIdsFor($userId));
    }
}
