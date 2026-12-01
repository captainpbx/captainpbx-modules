<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Http;

use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\PortalReadonly;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Security\UserSessionGate;
use CaptainPbx\CaptainCore\Telephony\ExtensionSelfService;
use CaptainPbx\CaptainCore\Telephony\SoftphoneBootstrap;
use CaptainPbx\Modules\Portal\Service\PortalHandoffService;
use CaptainPbx\Modules\Portal\Service\PortalHomeService;
use CaptainPbx\Modules\Portal\Service\PortalLoginService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class PortalController
{
    public function __construct(
        private readonly PortalLoginService $login,
        private readonly PortalHandoffService $handoff,
        private readonly PortalHomeService $home,
        private readonly ExtensionSelfService $features,
        private readonly SoftphoneBootstrap $phone,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
        private readonly UserSessionGate $auth,
        private readonly PortalReadonly $portalReadonly,
    ) {
    }

    #[Route('/api/v1/portal/login', name: 'captain_portal_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $user = $this->login->login($request, $request->toArray());

        return new JsonResponse([
            'user' => $this->portalReadonly->annotate($user),
            'csrf' => $this->csrf->token(),
            'mfa' => $this->auth->mfaSessionFlags(),
        ]);
    }

    #[Route('/api/v1/portal/handoff', name: 'captain_portal_handoff', methods: ['POST'], priority: 20)]
    public function handoff(Request $request): JsonResponse
    {
        $ticket = trim((string) ($request->toArray()['ticket'] ?? ''));
        $user = $this->handoff->consume($ticket);

        return new JsonResponse([
            'user' => $this->portalReadonly->annotate($user),
            'csrf' => $this->csrf->token(),
            'mfa' => $this->auth->mfaSessionFlags(),
        ]);
    }

    #[Route('/api/v1/portal/home', name: 'captain_portal_home', methods: ['GET'])]
    public function home(): JsonResponse
    {
        return new JsonResponse($this->home->home());
    }

    #[Route('/api/v1/portal/features', name: 'captain_portal_features_get', methods: ['GET'])]
    public function features(): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'portal.read');

        return new JsonResponse(['extension' => $this->features->snapshot($identity->id)]);
    }

    #[Route('/api/v1/portal/features', name: 'captain_portal_features_patch', methods: ['PATCH'])]
    public function updateFeatures(Request $request): JsonResponse
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'extensions.self.write');

        return new JsonResponse([
            'extension' => $this->features->updateFeatures($identity->id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/portal/phone/session', name: 'captain_portal_phone_session', methods: ['POST'])]
    public function phoneSession(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'webrtc.read');

        return new JsonResponse([
            'session' => $this->phone->session(null),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
