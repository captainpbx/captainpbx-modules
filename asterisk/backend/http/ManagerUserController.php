<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Asterisk\Service\ManagerUserService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ManagerUserController
{
    public function __construct(
        private readonly ManagerUserService $users,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/asterisk/users', name: 'captain_asterisk_users_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['users' => $this->users->list()]);
    }

    #[Route('/api/v1/asterisk/users', name: 'captain_asterisk_users_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->users->create($request->toArray());

        return new JsonResponse(['user' => $user, 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/asterisk/users/{id}', name: 'captain_asterisk_users_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['user' => $this->users->get($id)]);
    }

    #[Route('/api/v1/asterisk/users/{id}/secret', name: 'captain_asterisk_users_secret', methods: ['POST'])]
    public function rotate(string $id): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->rotateSecret($id),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/asterisk/users/{id}/enable', name: 'captain_asterisk_users_enable', methods: ['POST'])]
    public function enable(string $id): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->setStatus($id, 'active'),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/asterisk/users/{id}/disable', name: 'captain_asterisk_users_disable', methods: ['POST'])]
    public function disable(string $id): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->setStatus($id, 'disabled'),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/asterisk/users/{id}', name: 'captain_asterisk_users_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->users->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }
}
