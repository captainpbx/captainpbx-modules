<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Onboarding\Http;

use CaptainPbx\Modules\Onboarding\Service\OnboardingService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class OnboardingController
{
    public function __construct(
        private readonly OnboardingService $onboarding,
    ) {
    }

    #[Route('/api/v1/onboarding/status', name: 'captain_onboarding_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse(['onboarding' => $this->onboarding->status()]);
    }

    #[Route('/api/v1/onboarding/license', name: 'captain_onboarding_license_get', methods: ['GET'])]
    public function license(): JsonResponse
    {
        return new JsonResponse($this->onboarding->licenseDocument());
    }

    #[Route('/api/v1/onboarding/license', name: 'captain_onboarding_license_accept', methods: ['POST'])]
    public function acceptLicense(Request $request): JsonResponse
    {
        $payload = $request->toArray();

        return new JsonResponse($this->onboarding->acceptLicense((bool) ($payload['accepted'] ?? false)));
    }

    #[Route('/api/v1/onboarding/locale', name: 'captain_onboarding_locale', methods: ['POST'])]
    public function locale(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        return new JsonResponse($this->onboarding->saveLocale(
            (string) ($payload['language'] ?? ''),
            (string) ($payload['timezone'] ?? ''),
        ));
    }

    #[Route('/api/v1/onboarding/replace-admin', name: 'captain_onboarding_replace_admin', methods: ['POST'])]
    public function replaceAdmin(Request $request): JsonResponse
    {
        $payload = $request->toArray();

        return new JsonResponse($this->onboarding->replaceAdmin(
            $request,
            (string) ($payload['username'] ?? ''),
            isset($payload['email']) ? (string) $payload['email'] : null,
            (string) ($payload['password'] ?? ''),
        ));
    }

    #[Route('/api/v1/onboarding/shield-setup', name: 'captain_onboarding_shield_setup', methods: ['POST'])]
    public function shieldSetup(Request $request): JsonResponse
    {
        return new JsonResponse($this->onboarding->shieldSetup($request->toArray()));
    }

    #[Route('/api/v1/onboarding/remind-shield', name: 'captain_onboarding_remind_shield', methods: ['POST'])]
    public function remindShield(): JsonResponse
    {
        return new JsonResponse($this->onboarding->remindShield());
    }

    #[Route('/api/v1/onboarding/skip-extension', name: 'captain_onboarding_skip_extension', methods: ['POST'])]
    public function skipExtension(): JsonResponse
    {
        return new JsonResponse($this->onboarding->skipExtension());
    }

    #[Route('/api/v1/onboarding/complete', name: 'captain_onboarding_complete', methods: ['POST'])]
    public function complete(): JsonResponse
    {
        return new JsonResponse($this->onboarding->complete());
    }

    #[Route('/api/v1/onboarding/restart', name: 'captain_onboarding_restart', methods: ['POST'])]
    public function restart(): JsonResponse
    {
        return new JsonResponse($this->onboarding->restart());
    }
}
