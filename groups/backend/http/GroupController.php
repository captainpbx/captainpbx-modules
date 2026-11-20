<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Groups\Service\GroupService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class GroupController
{
    public function __construct(
        private readonly GroupService $groups,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/groups', name: 'captain_groups_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['groups' => $this->groups->list()]);
    }

    #[Route('/api/v1/groups', name: 'captain_groups_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->groups->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/groups/{id}', name: 'captain_groups_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['group' => $this->groups->get($id)]);
    }

    #[Route('/api/v1/groups/{id}', name: 'captain_groups_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->groups->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/groups/{id}', name: 'captain_groups_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->groups->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/groups/{id}/members', name: 'captain_groups_list_members', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 10)]
    public function listMembers(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->groups->listMembers(
            $id,
            $request->query->getInt('page', 1),
            $request->query->getInt('per_page', 25),
        ));
    }

    #[Route('/api/v1/groups/{id}/members', name: 'captain_groups_add_member', methods: ['POST'])]
    public function addMember(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->groups->addMember($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/groups/{id}/members/remove', name: 'captain_groups_remove_members', methods: ['POST'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 20)]
    public function removeMembers(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->groups->removeMembers($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/groups/{id}/members/{userId}', name: 'captain_groups_remove_member', methods: ['DELETE'])]
    public function removeMember(string $id, string $userId): JsonResponse
    {
        return new JsonResponse([
            'group' => $this->groups->removeMember($id, $userId),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
