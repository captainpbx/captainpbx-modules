<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Http;

use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\Modules\CaptainShield\Service\FirewallService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainShieldController
{
    public function __construct(
        private readonly FirewallService $firewall,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/captainshield/status', name: 'captain_captainshield_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse(['firewall' => $this->firewall->status()]);
    }

    #[Route('/api/v1/captainshield/lists', name: 'captain_captainshield_lists', methods: ['GET'])]
    public function lists(Request $request): JsonResponse
    {
        $kind = (string) $request->query->get('kind', 'admin');
        $query = (string) $request->query->get('q', '');
        $page = (int) $request->query->get('page', 1);
        $perPage = (int) $request->query->get('per_page', 25);

        return new JsonResponse($this->firewall->queryList($kind, $query, $page, $perPage));
    }

    #[Route('/api/v1/captainshield/apply', name: 'captain_captainshield_apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        $haveConsole = (bool) ($this->jsonBody($request)['have_console'] ?? false);

        return $this->ok($this->firewall->applyPolicy($haveConsole));
    }

    #[Route('/api/v1/captainshield/ports', name: 'captain_captainshield_ports', methods: ['PUT'])]
    public function ports(Request $request): JsonResponse
    {
        return $this->ok($this->firewall->saveListenPorts($request->toArray()));
    }

    #[Route('/api/v1/captainshield/setup', name: 'captain_captainshield_setup', methods: ['POST'])]
    public function setup(Request $request): JsonResponse
    {
        return $this->ok($this->firewall->completeSetup($request->toArray()));
    }

    #[Route('/api/v1/captainshield/lockdown', name: 'captain_captainshield_lockdown', methods: ['POST'])]
    public function lockdown(Request $request): JsonResponse
    {
        $haveConsole = (bool) ($request->toArray()['have_console'] ?? false);

        return $this->ok($this->firewall->emergencyLockdown($haveConsole));
    }

    #[Route('/api/v1/captainshield/reset', name: 'captain_captainshield_reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $haveConsole = (bool) ($request->toArray()['have_console'] ?? false);

        return $this->ok($this->firewall->resetPolicy($haveConsole));
    }

    #[Route('/api/v1/captainshield/move', name: 'captain_captainshield_move', methods: ['POST'])]
    public function move(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $entry = (string) ($data['entry'] ?? '');
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        $haveConsole = (bool) ($data['have_console'] ?? false);

        return $this->ok($this->firewall->moveEntry($entry, $from, $to, $haveConsole));
    }

    #[Route('/api/v1/captainshield/allow-my-ip', name: 'captain_captainshield_allow_my_ip', methods: ['POST'])]
    public function allowMyIp(Request $request): JsonResponse
    {
        $haveConsole = (bool) ($request->toArray()['have_console'] ?? false);

        return $this->ok($this->firewall->allowMyIp($haveConsole));
    }

    #[Route('/api/v1/captainshield/mode', name: 'captain_captainshield_mode', methods: ['POST'])]
    public function mode(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $mode = (string) ($data['mode'] ?? '');
        $haveConsole = (bool) ($data['have_console'] ?? false);

        return $this->ok($this->firewall->setMode($mode, $haveConsole));
    }

    #[Route('/api/v1/captainshield/sip-mode', name: 'captain_captainshield_sip_mode', methods: ['POST'])]
    public function sipMode(Request $request): JsonResponse
    {
        $mode = (string) ($request->toArray()['mode'] ?? '');

        return $this->ok($this->firewall->setSipMode($mode));
    }

    #[Route('/api/v1/captainshield/admin-allow', name: 'captain_captainshield_admin_allow_add', methods: ['POST'])]
    public function adminAllowAdd(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $entry = (string) ($data['entry'] ?? $data['cidr'] ?? '');
        $haveConsole = (bool) ($data['have_console'] ?? false);

        return $this->ok($this->firewall->addAdminAllow($entry, $haveConsole));
    }

    #[Route('/api/v1/captainshield/admin-allow/revoke', name: 'captain_captainshield_admin_allow_revoke', methods: ['POST'])]
    public function adminAllowRevoke(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $entry = (string) ($data['entry'] ?? $data['cidr'] ?? '');

        return $this->ok($this->firewall->revokeAdminAllow($entry));
    }

    #[Route('/api/v1/captainshield/trusted', name: 'captain_captainshield_trusted_add', methods: ['POST'])]
    public function trustedAdd(Request $request): JsonResponse
    {
        return $this->adminAllowAdd($request);
    }

    #[Route('/api/v1/captainshield/trusted/revoke', name: 'captain_captainshield_trusted_revoke', methods: ['POST'])]
    public function trustedRevoke(Request $request): JsonResponse
    {
        return $this->adminAllowRevoke($request);
    }

    #[Route('/api/v1/captainshield/sip-allow', name: 'captain_captainshield_sip_allow', methods: ['POST'])]
    public function sipAllow(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $entry = (string) ($data['entry'] ?? $data['cidr'] ?? '');

        return $this->ok($this->firewall->addSipAllow($entry));
    }

    #[Route('/api/v1/captainshield/sip-allow/revoke', name: 'captain_captainshield_sip_revoke', methods: ['POST'])]
    public function sipRevoke(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $entry = (string) ($data['entry'] ?? $data['cidr'] ?? '');

        return $this->ok($this->firewall->revokeSipAllow($entry));
    }

    #[Route('/api/v1/captainshield/block', name: 'captain_captainshield_block_add', methods: ['POST'])]
    public function blockAdd(Request $request): JsonResponse
    {
        $entry = (string) ($request->toArray()['entry'] ?? '');

        return $this->ok($this->firewall->addBlock($entry));
    }

    #[Route('/api/v1/captainshield/block/revoke', name: 'captain_captainshield_block_revoke', methods: ['POST'])]
    public function blockRevoke(Request $request): JsonResponse
    {
        $entry = (string) ($request->toArray()['entry'] ?? '');

        return $this->ok($this->firewall->revokeBlock($entry));
    }

    #[Route('/api/v1/captainshield/geo', name: 'captain_captainshield_geo', methods: ['POST'])]
    public function geo(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $haveConsole = (bool) ($data['have_console'] ?? false);

        return $this->ok($this->firewall->setGeo($data, $haveConsole));
    }

    #[Route('/api/v1/captainshield/ids', name: 'captain_captainshield_ids', methods: ['POST'])]
    public function ids(Request $request): JsonResponse
    {
        return $this->ok($this->firewall->setIds($request->toArray()));
    }

    #[Route('/api/v1/captainshield/rates', name: 'captain_captainshield_rates', methods: ['POST'])]
    public function rates(Request $request): JsonResponse
    {
        return $this->ok($this->firewall->setRates($request->toArray()));
    }

    #[Route('/api/v1/captainshield/threat', name: 'captain_captainshield_threat', methods: ['POST'])]
    public function threat(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : null;
        $apiKey = isset($data['api_key']) ? (string) $data['api_key'] : (isset($data['key']) ? (string) $data['key'] : null);
        $refresh = (bool) ($data['refresh'] ?? false);

        return $this->ok($this->firewall->configureThreat($enabled, $apiKey, $refresh));
    }

    #[Route('/api/v1/captainshield/ban', name: 'captain_captainshield_ban', methods: ['POST'])]
    public function ban(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $ip = (string) ($data['ip'] ?? '');
        $hours = (int) ($data['hours'] ?? 1);

        return $this->ok($this->firewall->ban($ip, $hours));
    }

    #[Route('/api/v1/captainshield/unban', name: 'captain_captainshield_unban', methods: ['POST'])]
    public function unban(Request $request): JsonResponse
    {
        $ip = (string) ($request->toArray()['ip'] ?? '');

        return $this->ok($this->firewall->unban($ip));
    }

    #[Route('/api/v1/captainshield/reload', name: 'captain_captainshield_reload', methods: ['POST'])]
    public function reload(): JsonResponse
    {
        return $this->ok($this->firewall->reload());
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(Request $request): array
    {
        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $firewall
     */
    private function ok(array $firewall): JsonResponse
    {
        return new JsonResponse([
            'firewall' => $firewall,
            'csrf' => $this->csrf->token(),
        ]);
    }
}
