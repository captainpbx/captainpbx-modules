<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Http;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;
use CaptainPbx\Modules\CaptainCode\Service\CodeAudio;
use CaptainPbx\Modules\CaptainCode\Service\CodeService;
use CaptainPbx\Modules\CaptainCode\Service\CodeSettings;
use CaptainPbx\Modules\CaptainCode\Service\IncidentService;
use CaptainPbx\Modules\CaptainCode\Service\LocationService;
use CaptainPbx\Modules\CaptainCode\Service\ReportService;
use CaptainPbx\Modules\CaptainCode\Service\TemplateCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainCodeController
{
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CodeService $codes,
        private readonly LocationService $locations,
        private readonly CodeSettings $settings,
        private readonly IncidentService $incidents,
        private readonly ReportService $reports,
        private readonly TemplateCatalog $templates,
        private readonly CodeAudio $audio,
        private readonly RecordsFactory $factory,
        private readonly ExtensionLookup $extensions,
        private readonly PromptLookup $prompts,
        private readonly TeamDirectory $teams,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    // ---- options and settings ----

    #[Route('/api/v1/captaincode/options', methods: ['GET'], priority: 40)]
    public function options(): JsonResponse
    {
        $ctx = $this->ctx('captaincode.read');
        $id = $this->session->requireIdentity();
        $tid = (string) $ctx->tenantId();
        $ext = [];
        try {
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->filter([], 'number') as $h) {
                $ext[] = ['id' => (string) $h['id'], 'number' => (string) $h['number'], 'name' => (string) ($h['display_name'] ?? ''), 'team_id' => (string) ($h['team_id'] ?? '')];
            }
        } catch (\Throwable) {
            foreach ($this->extensions->compileHints() as $h) {
                if ((string) $h['tenant_id'] === $tid) {
                    $ext[] = ['id' => (string) $h['id'], 'number' => (string) $h['number'], 'name' => (string) $h['display_name'], 'team_id' => ''];
                }
            }
        }
        usort($ext, static fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));
        $pick = function (string $table, string $label) use ($ctx): array {
            $out = [];
            try {
                foreach ($this->factory->tenant($table, $ctx)->filter([], 'extension') as $r) {
                    $out[] = ['id' => (string) $r['id'], 'number' => (string) $r['extension'], 'name' => (string) $r['name'], 'enabled' => (bool) ($r['enabled'] ?? true), 'busy_mode' => (string) ($r['busy_mode'] ?? '')];
                }
            } catch (\Throwable) {
            }

            return $out;
        };
        $teams = [];
        try {
            foreach ($this->teams->listTeams() as $t) {
                $teams[] = ['id' => (string) $t['id'], 'name' => (string) $t['name']];
            }
        } catch (\Throwable) {
        }

        return new JsonResponse([
            'page_groups' => $pick('page_groups', 'page group'),
            'ring_groups' => $pick('ringgroups', 'ring group'),
            'extensions' => $ext,
            'teams' => $teams,
            'prompts' => array_map(static fn (array $p): array => [
                'id' => (string) $p['id'], 'name' => (string) $p['name'], 'stream_url' => '/api/v1/prompts/' . $p['id'] . '/stream',
            ], $this->prompts->listReady($ctx)),
            // Voices only when Captain AI is set up and allowed for this organization.
            'voices' => $this->audio->available($ctx) ? $this->audio->voices() : [],
            'voice_available' => $this->audio->available($ctx),
            'templates' => $this->templates->sets(),
            'colors' => CodeService::COLORS,
            'settings' => $this->settings->get($ctx),
            'can' => [
                'write' => $this->authorizer->can($id, 'captaincode.write'),
                'respond' => $this->authorizer->can($id, 'captaincode.respond'),
                'activate' => $this->authorizer->can($id, 'captaincode.activate'),
                'record' => $this->authorizer->can($id, 'prompts.write'),
            ],
        ]);
    }

    #[Route('/api/v1/captaincode/settings', methods: ['GET'], priority: 40)]
    public function getSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->settings->get($this->ctx('captaincode.read'))]);
    }

    #[Route('/api/v1/captaincode/settings', methods: ['PUT'], priority: 40)]
    public function putSettings(Request $r): JsonResponse
    {
        return $this->ok(['settings' => $this->settings->save($this->ctx('captaincode.write'), $r->toArray())]);
    }

    #[Route('/api/v1/captaincode/speak', methods: ['POST'], priority: 40)]
    public function speak(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');
        $text = mb_substr(trim((string) ($r->toArray()['text'] ?? '')), 0, 700);
        $clip = $text !== '' ? $this->audio->clip($ctx, strtr($text, ['{location}' => 'Room 12', '{department}' => 'Main building', '{code_name}' => 'Code Blue', '{organization_name}' => (string) $this->settings->get($ctx)['organization_name'], '{hospital_name}' => (string) $this->settings->get($ctx)['organization_name']]), (string) ($r->toArray()['voice'] ?? '')) : null;

        return $this->ok(['text' => $text, 'url' => $clip !== null ? '/api/v1/captaincode/clips/' . basename($clip) : null]);
    }

    #[Route('/api/v1/captaincode/clips/{hash}', methods: ['GET'], requirements: ['hash' => '[a-f0-9]{40}'], priority: 40)]
    public function clip(string $hash): Response
    {
        $ctx = $this->ctx('captaincode.read');
        $path = (new \CaptainPbx\CaptainCore\Media\TenantMediaPaths())->tenantRoot((string) $ctx->tenantId()) . '/captaincode/speech/' . $hash . '.wav';
        if (!is_file($path)) {
            throw new \CaptainPbx\CaptainCore\Http\NotFoundException('Clip not found');
        }

        return new \Symfony\Component\HttpFoundation\BinaryFileResponse($path, 200, ['Content-Type' => 'audio/wav']);
    }

    // ---- codes ----

    #[Route('/api/v1/captaincode/codes', methods: ['GET'], priority: 40)]
    public function listCodes(): JsonResponse
    {
        return new JsonResponse(['codes' => $this->codes->list($this->ctx('captaincode.read'))]);
    }

    #[Route('/api/v1/captaincode/codes', methods: ['POST'], priority: 40)]
    public function createCode(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');

        return $this->ok(['code' => $this->codes->create($ctx, $r->toArray(), $this->who())], 201);
    }

    #[Route('/api/v1/captaincode/codes/{id}', methods: ['GET'], requirements: ['id' => self::ULID], priority: 40)]
    public function getCode(string $id): JsonResponse
    {
        return new JsonResponse(['code' => $this->codes->get($this->ctx('captaincode.read'), $id)]);
    }

    #[Route('/api/v1/captaincode/codes/{id}', methods: ['PATCH'], requirements: ['id' => self::ULID], priority: 40)]
    public function updateCode(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');

        return $this->ok(['code' => $this->codes->update($ctx, $id, $r->toArray(), $this->who())]);
    }

    #[Route('/api/v1/captaincode/codes/{id}', methods: ['DELETE'], requirements: ['id' => self::ULID], priority: 40)]
    public function deleteCode(string $id): JsonResponse
    {
        $this->codes->delete($this->ctx('captaincode.write'), $id, $this->who());

        return $this->ok(['deleted' => true]);
    }

    #[Route('/api/v1/captaincode/codes/{id}/enabled', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function enableCode(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');

        return $this->ok(['code' => $this->codes->setEnabled($ctx, $id, (bool) ($r->toArray()['enabled'] ?? true), $this->who())]);
    }

    #[Route('/api/v1/captaincode/codes/{id}/live', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function liveCode(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');

        return $this->ok(['code' => $this->codes->setLive($ctx, $id, (bool) ($r->toArray()['live'] ?? true), $this->who())]);
    }

    #[Route('/api/v1/captaincode/codes/{id}/readiness', methods: ['GET'], requirements: ['id' => self::ULID], priority: 40)]
    public function readiness(string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.read');

        return new JsonResponse($this->codes->readiness($ctx, $this->codes->row($ctx, $id)));
    }

    #[Route('/api/v1/captaincode/codes/{id}/test-call', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function testCall(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');
        $loc = (string) ($r->toArray()['location'] ?? '');

        return $this->ok($this->incidents->activateFromWeb($ctx, $id, $loc, $this->who(), true, 'web'), 201);
    }

    // ---- locations ----

    #[Route('/api/v1/captaincode/locations', methods: ['GET'], priority: 40)]
    public function listLocations(): JsonResponse
    {
        return new JsonResponse(['locations' => $this->locations->list($this->ctx('captaincode.read'))]);
    }

    #[Route('/api/v1/captaincode/locations', methods: ['POST'], priority: 40)]
    public function createLocation(Request $r): JsonResponse
    {
        return $this->ok(['location' => $this->locations->save($this->ctx('captaincode.write'), null, $r->toArray())], 201);
    }

    #[Route('/api/v1/captaincode/locations/{id}', methods: ['PATCH'], requirements: ['id' => self::ULID], priority: 40)]
    public function updateLocation(Request $r, string $id): JsonResponse
    {
        return $this->ok(['location' => $this->locations->save($this->ctx('captaincode.write'), $id, $r->toArray())]);
    }

    #[Route('/api/v1/captaincode/locations/{id}', methods: ['DELETE'], requirements: ['id' => self::ULID], priority: 40)]
    public function deleteLocation(string $id): JsonResponse
    {
        $this->locations->delete($this->ctx('captaincode.write'), $id);

        return $this->ok(['deleted' => true]);
    }

    #[Route('/api/v1/captaincode/locations/import', methods: ['POST'], priority: 45)]
    public function importLocations(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captaincode.write');
        $body = $r->toArray();
        $rows = is_array($body['rows'] ?? null) ? array_values(array_filter($body['rows'], 'is_array')) : [];

        return $this->ok($this->locations->import($ctx, $rows, (bool) ($body['dry_run'] ?? false)));
    }

    #[Route('/api/v1/captaincode/locations/export', methods: ['GET'], priority: 45)]
    public function exportLocations(): Response
    {
        $csv = $this->locations->exportCsv($this->ctx('captaincode.read'));

        return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="locations.csv"']);
    }

    // ---- incidents ----

    #[Route('/api/v1/captaincode/incidents', methods: ['GET'], priority: 40)]
    public function listIncidents(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captaincode.read');

        return new JsonResponse($this->incidents->list($ctx, $r->query->all(), (int) $r->query->get('page', 1), (int) $r->query->get('per_page', 25)));
    }

    #[Route('/api/v1/captaincode/incidents/active', methods: ['GET'], priority: 45)]
    public function activeIncidents(): JsonResponse
    {
        return new JsonResponse(['incidents' => $this->incidents->active($this->ctx('captaincode.read'))]);
    }

    #[Route('/api/v1/captaincode/incidents', methods: ['POST'], priority: 40)]
    public function activate(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captaincode.activate');
        $b = $r->toArray();
        $method = (string) ($b['method'] ?? 'web') === 'api' ? 'api' : 'web';

        return $this->ok($this->incidents->activateFromWeb($ctx, (string) ($b['code_id'] ?? ''), (string) ($b['location'] ?? ''), $this->who(), false, $method), 201);
    }

    #[Route('/api/v1/captaincode/incidents/{id}', methods: ['GET'], requirements: ['id' => self::ULID], priority: 40)]
    public function incident(string $id): JsonResponse
    {
        return new JsonResponse($this->incidents->detail($this->ctx('captaincode.read'), $id));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/responses', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function respond(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');
        $b = $r->toArray();
        $identity = $this->session->requireIdentity();
        $channel = (string) ($b['channel'] ?? 'admin_portal') === 'api' ? 'api' : 'admin_portal';

        return $this->ok($this->incidents->respondFromWeb($ctx, $id, (string) ($b['kind'] ?? ''), $channel, $this->who(), $identity->id));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/acknowledge', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function acknowledge(string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');

        return $this->ok($this->incidents->acknowledge($ctx, $id, $this->who(), $this->session->requireIdentity()->id));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/resolve', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function resolve(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');

        return $this->ok($this->incidents->close($ctx, $id, 'resolved', (string) ($r->toArray()['notes'] ?? ''), $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/false-alarm', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function falseAlarm(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');

        return $this->ok($this->incidents->close($ctx, $id, 'false_alarm', (string) ($r->toArray()['notes'] ?? ''), $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/notes', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function note(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');

        return $this->ok($this->incidents->addNote($ctx, $id, (string) ($r->toArray()['note'] ?? ''), $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/location', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function location(Request $r, string $id): JsonResponse
    {
        $ctx = $this->ctx('captaincode.respond');

        return $this->ok($this->incidents->setLocation($ctx, $id, (string) ($r->toArray()['location'] ?? ''), $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/repeat', methods: ['POST'], requirements: ['id' => self::ULID], priority: 40)]
    public function repeat(string $id): JsonResponse
    {
        return $this->ok($this->incidents->repeat($this->ctx('captaincode.respond'), $id, $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/actions/{actionId}/retry', methods: ['POST'], requirements: ['id' => self::ULID, 'actionId' => self::ULID], priority: 40)]
    public function retry(string $id, string $actionId): JsonResponse
    {
        return $this->ok($this->incidents->retry($this->ctx('captaincode.respond'), $id, $actionId, $this->who()));
    }

    #[Route('/api/v1/captaincode/incidents/{id}/export', methods: ['GET'], requirements: ['id' => self::ULID], priority: 40)]
    public function exportIncident(Request $r, string $id): Response
    {
        $ctx = $this->ctx('captaincode.read');
        $detail = $this->incidents->detail($ctx, $id);
        $name = 'incident-' . $detail['incident']['number'];
        if ($r->query->get('format') === 'csv') {
            $fh = fopen('php://temp', 'w+');
            fputcsv($fh, ['Time (UTC)', 'What happened', 'By'], escape: '');
            foreach ($detail['timeline'] as $e) {
                fputcsv($fh, [$e['at'], ReportService::describe($e), trim($e['actor'] . ' ' . $e['extension'])], escape: '');
            }
            rewind($fh);

            return new Response((string) stream_get_contents($fh), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $name . '.csv"']);
        }

        return new Response($this->reports->incidentPdf($ctx, $id), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . $name . '.pdf"']);
    }

    // ---- reports ----

    #[Route('/api/v1/captaincode/reports/summary', methods: ['GET'], priority: 40)]
    public function summary(Request $r): JsonResponse
    {
        return new JsonResponse($this->reports->summary($this->ctx('captaincode.read'), $r->query->all()));
    }

    #[Route('/api/v1/captaincode/reports/export', methods: ['GET'], priority: 40)]
    public function export(Request $r): Response
    {
        $ctx = $this->ctx('captaincode.read');
        $f = $r->query->all();

        return match ((string) $r->query->get('format', 'csv')) {
            'json' => new Response($this->reports->exportJson($ctx, $f), 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="captain-code-report.json"']),
            'pdf' => new Response($this->reports->exportPdf($ctx, $f), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="captain-code-report.pdf"']),
            default => new Response($this->reports->exportCsv($ctx, $f), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="captain-code-report.csv"']),
        };
    }

    // ---- user portal: what each person may do comes from the code's people lists ----

    #[Route('/api/v1/captaincode/portal/state', methods: ['GET'], priority: 40)]
    public function portalState(): JsonResponse
    {
        [$ctx, $id, $org] = $this->portalCtx();

        return new JsonResponse($this->incidents->portalState($ctx, $id->id, $org));
    }

    #[Route('/api/v1/captaincode/portal/incidents', methods: ['POST'], priority: 40)]
    public function portalCall(Request $r): JsonResponse
    {
        [$ctx, $id, $org] = $this->portalCtx();
        $b = $r->toArray();
        $codeId = (string) ($b['code_id'] ?? '');
        $allowed = array_column($this->incidents->portalState($ctx, $id->id, $org)['can_call'], 'id');
        if (!in_array($codeId, $allowed, true)) {
            throw new \CaptainPbx\CaptainCore\Security\AccessDeniedException('You may not call this code.');
        }
        $this->incidents->activateFromWeb($ctx, $codeId, (string) ($b['location'] ?? ''), $id->username, false, 'portal');

        return $this->ok($this->incidents->portalState($ctx, $id->id, $org), 201);
    }

    #[Route('/api/v1/captaincode/portal/incidents/{id}/{action}', methods: ['POST'], requirements: ['id' => self::ULID, 'action' => 'responses|resolve|false-alarm|notes|location|repeat'], priority: 40)]
    public function portalAction(Request $r, string $id, string $action): JsonResponse
    {
        [$ctx, $identity, $org] = $this->portalCtx();
        $b = $r->toArray();
        $this->incidents->assertPortalAccess($ctx, $id, $identity->id, $org, $action === 'responses');
        match ($action) {
            'responses' => $this->incidents->respondFromWeb($ctx, $id, (string) ($b['kind'] ?? ''), 'user_portal', $identity->username, $identity->id),
            'resolve' => $this->incidents->close($ctx, $id, 'resolved', (string) ($b['notes'] ?? ''), $identity->username),
            'false-alarm' => $this->incidents->close($ctx, $id, 'false_alarm', (string) ($b['notes'] ?? ''), $identity->username),
            'notes' => $this->incidents->addNote($ctx, $id, (string) ($b['note'] ?? ''), $identity->username),
            'location' => $this->incidents->setLocation($ctx, $id, (string) ($b['location'] ?? ''), $identity->username),
            'repeat' => $this->incidents->repeat($ctx, $id, $identity->username),
        };

        return $this->ok($this->incidents->portalState($ctx, $identity->id, $org));
    }

    /** @return array{0: TenantContext, 1: \CaptainPbx\CaptainCore\Security\Identity, 2: bool} */
    private function portalCtx(): array
    {
        $identity = $this->session->requireIdentity();
        $ctx = $this->current->requireTenant();

        return [$ctx, $identity, $this->authorizer->can($identity, 'captaincode.respond')];
    }

    private function ctx(string $permission): TenantContext
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);

        return $this->current->requireTenant();
    }

    private function who(): string
    {
        return $this->session->requireIdentity()->username;
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data + ['csrf' => $this->csrf->token()], $status);
    }
}
