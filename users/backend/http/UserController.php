<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\Users\Rbac\TenantRoleService;
use CaptainPbx\Modules\Users\Service\UserService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly TenantRoleService $tenantRoles,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/users', name: 'captain_users_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return new JsonResponse($this->users->listPage($request->query->all()));
    }

    #[Route('/api/v1/users', name: 'captain_users_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->users->create($request->toArray());

        return new JsonResponse(['user' => $user, 'csrf' => $this->csrf->token()], 201);
    }

    #[Route('/api/v1/users/roles', name: 'captain_users_roles', methods: ['GET'], priority: 20)]
    public function roles(Request $request): JsonResponse
    {
        return new JsonResponse(['roles' => $this->users->roles($request->query->all())]);
    }

    #[Route('/api/v1/users/roles/grantable', name: 'captain_users_roles_grantable', methods: ['GET'], priority: 30)]
    public function grantable(): JsonResponse
    {
        return new JsonResponse(['permissions' => $this->tenantRoles->grantable()]);
    }

    #[Route('/api/v1/users/tenant-roles', name: 'captain_users_tenant_roles_collection', methods: ['GET', 'POST'], priority: 30)]
    public function tenantRolesCollection(Request $request): JsonResponse
    {
        if ($request->isMethod('POST')) {
            return new JsonResponse([
                'role' => $this->tenantRoles->create($request->toArray()),
                'csrf' => $this->csrf->token(),
            ], 201);
        }
        $raw = $request->query->get('tenant_id');

        return new JsonResponse(['roles' => $this->tenantRoles->list(null, is_string($raw) ? $raw : null)]);
    }

    #[Route('/api/v1/users/tenant-roles/{id}', name: 'captain_users_tenant_roles_item', methods: ['GET', 'PATCH', 'DELETE'], priority: 30)]
    public function tenantRolesItem(string $id, Request $request): JsonResponse
    {
        $payload = $request->isMethod('GET') || $request->isMethod('DELETE')
            ? []
            : $request->toArray();
        $raw = $request->query->get('tenant_id');
        if (is_string($raw) && trim($raw) !== '' && !isset($payload['tenant_id'])) {
            $payload['tenant_id'] = trim($raw);
        }
        if ($request->isMethod('DELETE')) {
            $this->tenantRoles->delete($id, null, $payload['tenant_id'] ?? null);

            return new JsonResponse(['csrf' => $this->csrf->token()]);
        }
        if ($request->isMethod('PATCH')) {
            return new JsonResponse([
                'role' => $this->tenantRoles->update($id, $payload),
                'csrf' => $this->csrf->token(),
            ]);
        }

        return new JsonResponse(['role' => $this->tenantRoles->get($id)]);
    }

    #[Route('/api/v1/users/lookup', name: 'captain_users_lookup', methods: ['GET'], priority: 20)]
    public function lookup(Request $request): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->lookupByUsername((string) $request->query->get('username', '')),
        ]);
    }

    #[Route('/api/v1/users/bulk-delete', name: 'captain_users_bulk_delete', methods: ['POST'], priority: 10)]
    public function bulkDelete(Request $request): JsonResponse
    {
        $payload = $request->toArray();

        return new JsonResponse([
            ...$this->users->bulkDelete(is_array($payload['ids'] ?? null) ? $payload['ids'] : []),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/password', name: 'captain_users_get_password', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 15)]
    public function password(string $id): JsonResponse
    {
        return new JsonResponse(['user' => $this->users->revealPassword($id)]);
    }

    #[Route('/api/v1/users/{id}', name: 'captain_users_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->users->delete($id);

        return new JsonResponse(['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/users/{id}', name: 'captain_users_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse(['user' => $this->users->get($id)]);
    }

    #[Route('/api/v1/users/{id}', name: 'captain_users_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/disable', name: 'captain_users_disable', methods: ['POST'])]
    public function disable(string $id): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->setStatus($id, 'disabled'),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/enable', name: 'captain_users_enable', methods: ['POST'])]
    public function enable(string $id): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->setStatus($id, 'active'),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/roles', name: 'captain_users_assign_role', methods: ['POST'])]
    public function assignRole(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->assignRole($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/extensions', name: 'captain_users_assign_extension', methods: ['POST'])]
    public function assignExtension(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->assignExtension($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/extensions/{extensionId}', name: 'captain_users_unassign_extension', methods: ['DELETE'])]
    public function unassignExtension(string $id, string $extensionId): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->unassignExtension($id, $extensionId),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/users/{id}/tenants', name: 'captain_users_add_tenant', methods: ['POST'])]
    public function addToTenant(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->users->addToTenant($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
