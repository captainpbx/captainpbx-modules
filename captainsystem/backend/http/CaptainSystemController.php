<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Http;

use CaptainPbx\Modules\CaptainSystem\Service\LocaleService;
use CaptainPbx\Modules\CaptainSystem\Service\MailService;
use CaptainPbx\Modules\CaptainSystem\Service\NetworkService;
use CaptainPbx\Modules\CaptainSystem\Service\UpdatesService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainSystemController
{
    public function __construct(
        private readonly LocaleService $locale,
        private readonly MailService $mail,
        private readonly NetworkService $network,
        private readonly UpdatesService $updates,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/captainsystem', name: 'captain_captainsystem_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        $payload = $this->locale->get();
        $payload['mail'] = $this->mail->get();

        return new JsonResponse(['captainsystem' => $payload]);
    }

    #[Route('/api/v1/captainsystem', name: 'captain_captainsystem_save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        return new JsonResponse([
            'captainsystem' => $this->locale->save($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainsystem/mail', name: 'captain_captainsystem_mail_get', methods: ['GET'])]
    public function mailGet(): JsonResponse
    {
        return new JsonResponse(['mail' => $this->mail->get()]);
    }

    #[Route('/api/v1/captainsystem/mail', name: 'captain_captainsystem_mail_save', methods: ['PUT'])]
    public function mailSave(Request $request): JsonResponse
    {
        return new JsonResponse([
            'mail' => $this->mail->save($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainsystem/mail/test', name: 'captain_captainsystem_mail_test', methods: ['POST'])]
    public function mailTest(Request $request): JsonResponse
    {
        return new JsonResponse([
            'result' => $this->mail->sendTest($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainsystem/network', name: 'captain_captainsystem_network_get', methods: ['GET'])]
    public function networkGet(): JsonResponse
    {
        return new JsonResponse(['network' => $this->network->get()]);
    }

    #[Route('/api/v1/captainsystem/network', name: 'captain_captainsystem_network_save', methods: ['PUT'])]
    public function networkSave(Request $request): JsonResponse
    {
        return new JsonResponse([
            'network' => $this->network->save($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/captainsystem/updates', name: 'captain_captainsystem_updates_get', methods: ['GET'])]
    public function updatesGet(): JsonResponse
    {
        return new JsonResponse(['updates' => $this->updates->get()]);
    }

    #[Route('/api/v1/captainsystem/updates', name: 'captain_captainsystem_updates_apply', methods: ['POST'])]
    public function updatesApply(Request $request): JsonResponse
    {
        return new JsonResponse([
            'updates' => $this->updates->apply($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
