<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Service;

use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;

final class GroupsTeamDirectory implements TeamDirectory
{
    public function __construct(
        private readonly GroupsTeamStore $store,
    ) {
    }

    public function listTeams(): array
    {
        return $this->store->catalog();
    }

    public function findTeam(string $id): ?array
    {
        return $this->store->find($id);
    }

    public function resolveAndAssign(?string $teamId, ?string $teamName, ?string $ownerUserId): array
    {
        return $this->store->resolveAndAssign($teamId, $teamName, $ownerUserId);
    }

    public function teamsForUsers(array $userIds, ?string $tenantId = null): array
    {
        return $this->store->teamsForUsers($userIds, $tenantId);
    }
}
