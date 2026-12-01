<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Security\PortalReadonly;
use CaptainPbx\Modules\Auth\Identity\IdentityProviderCatalog;
use CaptainPbx\Modules\Auth\Service\AuthService;
use CaptainPbx\Modules\Auth\Service\PreferenceService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly PreferenceService $preferences,
        private readonly CsrfTokenManager $csrf,
        private readonly IdentityProviderCatalog $providers,
        private readonly PortalReadonly $portalReadonly,
    ) {
    }

    #[Route('/api/v1/auth/csrf', name: 'captain_auth_csrf', methods: ['GET'])]
    public function csrf(): JsonResponse
    {
        return new JsonResponse(['token' => $this->csrf->token()]);
    }

    #[Route('/api/v1/auth/me', name: 'captain_auth_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        return new JsonResponse([
            'user' => $this->portalReadonly->annotate($this->auth->me()),
            'preferences' => $this->preferences->get(),
            'mfa' => $this->auth->mfaSessionFlags(),
        ]);
    }

    #[Route('/api/v1/auth/preferences', name: 'captain_auth_preferences_get', methods: ['GET'])]
    public function preferences(): JsonResponse
    {
        return new JsonResponse(['preferences' => $this->preferences->get()]);
    }

    #[Route('/api/v1/auth/preferences', name: 'captain_auth_preferences_save', methods: ['PUT'])]
    public function savePreferences(Request $request): JsonResponse
    {
        return new JsonResponse(['preferences' => $this->preferences->save($request->toArray())]);
    }

    #[Route('/api/v1/auth/providers', name: 'captain_auth_providers', methods: ['GET'])]
    public function providers(): JsonResponse
    {
        return new JsonResponse(['providers' => $this->providers->describe()]);
    }

    #[Route('/api/v1/auth/login', name: 'captain_auth_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $user = $this->auth->login(
            $request,
            (string) ($payload['login'] ?? ''),
            (string) ($payload['password'] ?? ''),
        );

        return new JsonResponse([
            'user' => $user,
            'preferences' => $this->preferences->get(),
            'csrf' => $this->csrf->token(),
            'mfa' => $this->auth->mfaSessionFlags(),
        ]);
    }

    #[Route('/api/v1/auth/logout', name: 'captain_auth_logout', methods: ['POST'])]
    public function logout(): JsonResponse
    {
        $this->auth->logout();

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/auth/password', name: 'captain_auth_password', methods: ['POST'])]
    public function password(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $this->auth->changePassword(
            (string) ($payload['current_password'] ?? ''),
            (string) ($payload['password'] ?? ''),
        );

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/auth/platform-admins', name: 'captain_auth_platform_admins_list', methods: ['GET'])]
    public function platformAdmins(): JsonResponse
    {
        return new JsonResponse(['admins' => $this->auth->listPlatformAdmins()]);
    }

    #[Route('/api/v1/auth/platform-admins', name: 'captain_auth_platform_admins_create', methods: ['POST'])]
    public function createPlatformAdmin(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $email = $payload['email'] ?? null;

        return new JsonResponse([
            'admin' => $this->auth->createPlatformAdminAsOperator(
                (string) ($payload['username'] ?? ''),
                is_string($email) ? $email : null,
                (string) ($payload['password'] ?? ''),
                ($payload['readonly'] ?? false) === true || ($payload['readonly'] ?? false) === 1 || ($payload['readonly'] ?? null) === '1',
            ),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/auth/platform-admins/{id}', name: 'captain_auth_platform_admins_password', methods: ['PATCH'])]
    public function setPlatformAdminPassword(string $id, Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $this->auth->setPlatformAdminPassword($id, (string) ($payload['password'] ?? ''));

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/auth/platform-admins/{id}', name: 'captain_auth_platform_admins_delete', methods: ['DELETE'])]
    public function deletePlatformAdmin(string $id): JsonResponse
    {
        $loggedOut = $this->auth->deletePlatformAdmin($id);

        return new JsonResponse(['ok' => true, 'logged_out' => $loggedOut, 'csrf' => $this->csrf->token()]);
    }
}
