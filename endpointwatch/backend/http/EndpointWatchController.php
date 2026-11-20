<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Http;

use CaptainPbx\Modules\EndpointWatch\Service\AlertService;
use CaptainPbx\Modules\EndpointWatch\Service\AlertSettingsService;
use CaptainPbx\Modules\EndpointWatch\Service\MonitorService;
use CaptainPbx\Modules\EndpointWatch\Service\TrunkHistoryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class EndpointWatchController
{
    public function __construct(
        private readonly MonitorService $monitor,
        private readonly AlertSettingsService $settings,
        private readonly AlertService $alerts,
        private readonly TrunkHistoryService $trunkHistory,
    ) {
    }

    #[Route('/api/v1/endpointwatch/monitor/snapshot', name: 'captain_endpointwatch_snapshot', methods: ['GET'])]
    public function snapshot(): JsonResponse
    {
        return new JsonResponse(['snapshot' => $this->monitor->snapshot()]);
    }

    #[Route('/api/v1/endpointwatch/monitor/summary', name: 'captain_endpointwatch_summary', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        return new JsonResponse(['summary' => $this->monitor->summary()]);
    }

    #[Route('/api/v1/endpointwatch/monitor/history', name: 'captain_endpointwatch_history', methods: ['GET'])]
    public function history(Request $request): JsonResponse
    {
        $range = (string) $request->query->get('range', '24h');

        return new JsonResponse([
            'range' => $range,
            'history' => $this->monitor->history($range),
            'trunks' => $this->trunkHistory->overallSeries($range),
        ]);
    }

    #[Route('/api/v1/endpointwatch/trunks/live', name: 'captain_endpointwatch_trunks_live', methods: ['GET'])]
    public function trunksLive(): JsonResponse
    {
        return new JsonResponse($this->trunkHistory->live());
    }

    #[Route('/api/v1/endpointwatch/trunks/{id}/history', name: 'captain_endpointwatch_trunk_history', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function trunkHistory(Request $request, string $id): JsonResponse
    {
        $range = (string) $request->query->get('range', '24h');

        return new JsonResponse($this->trunkHistory->trunkDetail($id, $range));
    }

    #[Route('/api/v1/endpointwatch/trunks/{id}/peak', name: 'captain_endpointwatch_trunk_peak', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function trunkPeak(Request $request, string $id): JsonResponse
    {
        $range = (string) $request->query->get('range', '24h');

        return new JsonResponse($this->trunkHistory->peak($id, $range));
    }

    #[Route('/api/v1/endpointwatch/trunks/{id}/pattern', name: 'captain_endpointwatch_trunk_pattern', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function trunkPattern(Request $request, string $id): JsonResponse
    {
        $range = (string) $request->query->get('range', '7d');

        return new JsonResponse($this->trunkHistory->pattern($id, $range));
    }

    #[Route('/api/v1/endpointwatch/endpoints/{id}/events', name: 'captain_endpointwatch_endpoint_events', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function endpointEvents(string $id): JsonResponse
    {
        return new JsonResponse(['events' => $this->monitor->extensionEvents($id)]);
    }

    #[Route('/api/v1/endpointwatch/endpoints/{id}/reg-history', name: 'captain_endpointwatch_endpoint_reg_history', methods: ['GET'], requirements: ['id' => '[0-9A-HJKMNP-TV-Z]{26}'])]
    public function regHistory(Request $request, string $id): JsonResponse
    {
        $range = (string) $request->query->get('range', '7d');

        return new JsonResponse($this->monitor->regHistoryDetail($id, $range));
    }

    #[Route('/api/v1/endpointwatch/alert-settings', name: 'captain_endpointwatch_alert_settings_get', methods: ['GET'])]
    public function getAlertSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->settings->get()]);
    }

    #[Route('/api/v1/endpointwatch/alert-settings', name: 'captain_endpointwatch_alert_settings_put', methods: ['PUT'])]
    public function putAlertSettings(Request $request): JsonResponse
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            $payload = [];
        }
        if (isset($payload['settings']) && is_array($payload['settings'])) {
            $payload = $payload['settings'];
        }

        return new JsonResponse(['settings' => $this->settings->put($payload)]);
    }

    #[Route('/api/v1/endpointwatch/alerts', name: 'captain_endpointwatch_alerts', methods: ['GET'])]
    public function alerts(): JsonResponse
    {
        return new JsonResponse(['alerts' => $this->alerts->listActive()]);
    }

    #[Route('/api/v1/endpointwatch/alerts/{id}/resolve', name: 'captain_endpointwatch_alert_resolve', methods: ['POST'], requirements: ['id' => '.+'])]
    public function resolveAlert(string $id): JsonResponse
    {
        // Prefer alert_key from path; also accept ULID row id by looking up.
        $result = $this->alerts->resolve($id);

        return new JsonResponse($result);
    }

    #[Route('/api/v1/endpointwatch/alerts/resolve-all', name: 'captain_endpointwatch_alerts_resolve_all', methods: ['POST'], priority: 10)]
    public function resolveAll(): JsonResponse
    {
        return new JsonResponse($this->alerts->resolveAll());
    }

    #[Route('/api/v1/endpointwatch/refresh', name: 'captain_endpointwatch_refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $result = $this->alerts->collectAndEvaluate();
        $payload = [];
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            $payload = [];
        }
        $range = (string) ($payload['range'] ?? $request->query->get('range', '24h'));
        if (!in_array($range, ['24h', '7d', '30d'], true)) {
            $range = '24h';
        }

        return new JsonResponse([
            'snapshot' => $result['snapshot'],
            'history' => $this->monitor->history($range),
            'trunks' => $this->trunkHistory->overallSeries($range),
            'range' => $range,
            'refreshed' => true,
        ]);
    }
}
