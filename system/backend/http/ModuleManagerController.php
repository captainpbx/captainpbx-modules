<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\System\Http;

use CaptainPbx\CaptainCore\Module\Channel\ModuleChannelService;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ModuleManagerController
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleChannelService $channel,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/system/modules', name: 'captain_system_modules_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.read');

        return new JsonResponse([
            'modules' => $this->channel->list(),
            'new_modules' => $this->channel->available(),
            'categories' => $this->modules->menuCategories(),
        ]);
    }

    #[Route('/api/v1/system/modules/channel/check', name: 'captain_system_modules_channel_check', methods: ['POST'])]
    public function channelCheck(): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.read');

        return new JsonResponse($this->channel->check() + ['new_modules' => $this->channel->available(), 'csrf' => $this->csrf->token()]);
    }

    /** Download, verify and install a module that is published on the channel but not on this appliance. */
    #[Route('/api/v1/system/modules/{id}/channel/install', name: 'captain_system_modules_channel_install', methods: ['POST'])]
    public function channelInstall(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');

        return new JsonResponse($this->channel->installNew($id) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/channel/download', name: 'captain_system_modules_channel_download', methods: ['POST'])]
    public function channelDownload(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');

        return new JsonResponse($this->channel->download($id) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/channel/apply', name: 'captain_system_modules_channel_apply', methods: ['POST'])]
    public function channelApply(string $id, Request $request): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $payload = $request->toArray();
        $auto = !array_key_exists('auto_rollback', $payload) || $payload['auto_rollback'] !== false;

        return new JsonResponse($this->channel->apply($id, $auto) + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/channel/rollback', name: 'captain_system_modules_channel_rollback', methods: ['POST'])]
    public function channelRollback(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');

        return new JsonResponse($this->channel->rollback($id, 'operator') + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/install', name: 'captain_system_modules_install', methods: ['POST'])]
    public function install(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $result = $this->modules->install($id);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/upgrade', name: 'captain_system_modules_upgrade', methods: ['POST'])]
    public function upgrade(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $result = $this->modules->upgrade($id);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/uninstall', name: 'captain_system_modules_uninstall', methods: ['POST'])]
    public function uninstall(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $result = $this->modules->uninstall($id);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/enable', name: 'captain_system_modules_enable', methods: ['POST'])]
    public function enable(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $result = $this->modules->enable($id);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/system/modules/{id}/disable', name: 'captain_system_modules_disable', methods: ['POST'])]
    public function disable(string $id): JsonResponse
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'system.modules.write');
        $result = $this->modules->disable($id);

        return new JsonResponse($result + ['csrf' => $this->csrf->token()]);
    }
}
