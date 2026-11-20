<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Http;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachSpeech;
use CaptainPbx\Modules\CaptainRemind\Service\ReminderAnalyticsService;
use CaptainPbx\Modules\CaptainRemind\Service\ReminderService;
use CaptainPbx\Modules\CaptainRemind\Service\CaptainRemindSettingsService;
use CaptainPbx\Modules\CaptainRemind\Service\TemplateCatalog;
use CaptainPbx\Modules\CaptainRemind\Service\TypeService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CaptainRemindController
{
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly TypeService $types,
        private readonly ReminderService $reminders,
        private readonly CaptainRemindSettingsService $settings,
        private readonly TemplateCatalog $templates,
        private readonly ReminderAnalyticsService $analytics,
        private readonly OutreachDispatcher $dispatcher,
        private readonly OutreachSpeech $speech,
        private readonly Connection $connection,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CsrfTokenManager $csrf,
        private readonly PromptLookup $prompts,
    ) {
    }

    // ---- Today, options, settings ----

    #[Route('/api/v1/captainremind/overview', methods: ['GET'], priority: 40)]
    public function overview(): JsonResponse
    {
        $ctx = $this->ctx('captainremind.read');

        return new JsonResponse($this->reminders->overview($ctx));
    }

    #[Route('/api/v1/captainremind/options', methods: ['GET'], priority: 40)]
    public function options(): JsonResponse
    {
        $ctx = $this->ctx('captainremind.read');
        $id = $this->session->requireIdentity();

        return new JsonResponse([
            'templates' => $this->templates->all(),
            'industries' => TemplateCatalog::INDUSTRIES,
            'voices' => $this->speech->voices(),
            'voice_available' => $this->speech->available($ctx),
            'caller_ids' => $this->callerIds($ctx),
            'prompts' => array_map(static fn (array $p): array => [
                'id' => (string) $p['id'],
                'name' => (string) $p['name'],
                'stream_url' => '/api/v1/prompts/' . $p['id'] . '/stream',
            ], $this->prompts->listReady($ctx)),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'settings' => $this->settings->get($ctx),
            'can' => [
                'write' => $this->authorizer->can($id, 'captainremind.write'),
                'worklist' => $this->authorizer->can($id, 'captainremind.worklist'),
                'admin' => $this->authorizer->can($id, 'captainremind.admin'),
                'record' => $this->authorizer->can($id, 'prompts.write'),
            ],
        ]);
    }

    #[Route('/api/v1/captainremind/settings', methods: ['GET'], priority: 40)]
    public function getSettings(): JsonResponse
    {
        return new JsonResponse(['settings' => $this->settings->get($this->ctx('captainremind.read'))]);
    }

    #[Route('/api/v1/captainremind/settings', methods: ['PUT', 'PATCH'], priority: 40)]
    public function saveSettings(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.admin');

        return $this->ok(['settings' => $this->settings->save($ctx, $r->toArray())]);
    }

    // ---- Types ----

    #[Route('/api/v1/captainremind/templates', methods: ['GET'], priority: 40)]
    public function templates(): JsonResponse
    {
        $this->ctx('captainremind.read');

        return new JsonResponse(['templates' => $this->templates->all(), 'industries' => TemplateCatalog::INDUSTRIES]);
    }

    #[Route('/api/v1/captainremind/types', methods: ['GET'], priority: 40)]
    public function listTypes(): JsonResponse
    {
        return new JsonResponse(['types' => $this->types->list($this->ctx('captainremind.read'))]);
    }

    #[Route('/api/v1/captainremind/types', methods: ['POST'], priority: 40)]
    public function createType(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.admin');

        return $this->ok(['type' => $this->types->create($ctx, $r->toArray())], 201);
    }

    #[Route('/api/v1/captainremind/types/preview', methods: ['POST'], priority: 45)]
    public function previewType(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.read');

        return $this->ok($this->types->preview($ctx, $this->draft($ctx, $r->toArray())));
    }

    #[Route('/api/v1/captainremind/speak', methods: ['POST'], priority: 45)]
    public function speak(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.read');
        $b = $r->toArray();

        return $this->ok($this->types->speakSample($ctx, (string) ($b['text'] ?? ''), (string) ($b['voice'] ?? ''), (string) ($b['language'] ?? 'en')));
    }

    #[Route('/api/v1/captainremind/types/test-call', methods: ['POST'], priority: 45)]
    public function testCall(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.admin');
        $body = $r->toArray();
        $number = trim((string) ($body['number'] ?? ''));
        if ($number === '') {
            throw new ValidationException(['number' => ['required']]);
        }

        return $this->ok($this->types->testCall($ctx, $this->draft($ctx, $body), $number, (string) ($body['dial_kind'] ?? 'extension')));
    }

    #[Route('/api/v1/captainremind/types/test-call/{id}', requirements: ['id' => self::ULID], methods: ['GET'], priority: 45)]
    public function testCallStatus(string $id): JsonResponse
    {
        return new JsonResponse($this->types->testStatus($this->ctx('captainremind.read'), $id));
    }

    #[Route('/api/v1/captainremind/types/{id}/readiness', requirements: ['id' => self::ULID], methods: ['GET'], priority: 45)]
    public function readiness(string $id): JsonResponse
    {
        return new JsonResponse($this->types->readiness($this->ctx('captainremind.read'), $id));
    }

    #[Route('/api/v1/captainremind/types/{id}/live', requirements: ['id' => self::ULID], methods: ['POST'], priority: 45)]
    public function live(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.admin');

        return $this->ok(['type' => $this->types->setLive($ctx, $id, !empty($r->toArray()['live']))]);
    }

    #[Route('/api/v1/captainremind/types/{id}', requirements: ['id' => self::ULID], methods: ['GET'], priority: 40)]
    public function getType(string $id): JsonResponse
    {
        return new JsonResponse(['type' => $this->types->get($this->ctx('captainremind.read'), $id)]);
    }

    #[Route('/api/v1/captainremind/types/{id}', requirements: ['id' => self::ULID], methods: ['PATCH', 'PUT'], priority: 40)]
    public function updateType(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.admin');

        return $this->ok(['type' => $this->types->update($ctx, $id, $r->toArray())]);
    }

    #[Route('/api/v1/captainremind/types/{id}', requirements: ['id' => self::ULID], methods: ['DELETE'], priority: 40)]
    public function deleteType(string $id): JsonResponse
    {
        $this->types->delete($this->ctx('captainremind.admin'), $id);

        return $this->ok(['deleted' => true]);
    }

    #[Route('/api/v1/captainremind/speech/{hash}', requirements: ['hash' => '[a-f0-9]{40}'], methods: ['GET'], priority: 40)]
    public function speech(string $hash): BinaryFileResponse
    {
        $ctx = $this->ctx('captainremind.read');
        $path = $this->speech->clipPath($ctx, $hash);
        if ($path === null) {
            throw new NotFoundException('Clip not found');
        }
        $res = new BinaryFileResponse($path);
        $res->headers->set('Content-Type', 'audio/wav');
        $res->headers->set('Cache-Control', 'private, max-age=3600');

        return $res;
    }

    // ---- Reminders ----

    #[Route('/api/v1/captainremind/reminders', methods: ['GET'], priority: 40)]
    public function listReminders(Request $r): JsonResponse
    {
        return new JsonResponse($this->reminders->list($this->ctx('captainremind.read'), $r->query->all()));
    }

    #[Route('/api/v1/captainremind/reminders', methods: ['POST'], priority: 40)]
    public function createReminder(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');

        return $this->ok(['reminder' => $this->reminders->create($ctx, $r->toArray(), 'manual')], 201);
    }

    #[Route('/api/v1/captainremind/reminders/batch', methods: ['POST'], priority: 45)]
    public function batch(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');
        $items = $r->toArray()['reminders'] ?? [];
        $created = 0;
        $updated = 0;
        $errors = [];
        foreach (array_slice(is_array($items) ? $items : [], 0, 1000) as $i => $item) {
            try {
                if (!is_array($item)) {
                    throw new ValidationException(['reminder' => ['invalid']]);
                }
                $ext = (string) ($item['external_id'] ?? '');
                if ($ext !== '') {
                    $res = $this->reminders->upsert($ctx, (string) ($item['source'] ?? 'api'), $ext, $item);
                    $res['created'] ? $created++ : $updated++;
                } else {
                    $this->reminders->create($ctx, $item, 'api');
                    $created++;
                }
            } catch (ValidationException $e) {
                $errors[] = ['index' => $i, 'errors' => $e->errors()];
            }
        }

        return $this->ok(['created' => $created, 'updated' => $updated, 'errors' => $errors]);
    }

    #[Route('/api/v1/captainremind/reminders/outcomes', methods: ['POST'], priority: 45)]
    public function outcomes(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.worklist');
        $items = $r->toArray()['outcomes'] ?? [];

        return $this->ok($this->reminders->outcomesBatch($ctx, is_array($items) ? $items : [], $this->who()));
    }

    #[Route('/api/v1/captainremind/reminders/by/{source}/{externalId}', requirements: ['source' => '[A-Za-z0-9_-]{1,32}', 'externalId' => '.{1,128}'], methods: ['PUT'], priority: 45)]
    public function upsert(string $source, string $externalId, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');
        $res = $this->reminders->upsert($ctx, $source, rawurldecode($externalId), $r->toArray());

        return $this->ok(['reminder' => $res['reminder'], 'created' => $res['created']], $res['created'] ? 201 : 200);
    }

    #[Route('/api/v1/captainremind/reminders/{id}', requirements: ['id' => self::ULID], methods: ['GET'], priority: 40)]
    public function getReminder(string $id): JsonResponse
    {
        return new JsonResponse(['reminder' => $this->reminders->get($this->ctx('captainremind.read'), $id)]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}', requirements: ['id' => self::ULID], methods: ['PATCH', 'PUT'], priority: 40)]
    public function updateReminder(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');

        return $this->ok(['reminder' => $this->reminders->update($ctx, $id, $r->toArray())]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}', requirements: ['id' => self::ULID], methods: ['DELETE'], priority: 40)]
    public function deleteReminder(string $id): JsonResponse
    {
        $this->reminders->delete($this->ctx('captainremind.write'), $id);

        return $this->ok(['deleted' => true]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}/outcome', requirements: ['id' => self::ULID], methods: ['POST'], priority: 45)]
    public function outcome(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.worklist');

        return $this->ok(['reminder' => $this->reminders->recordOutcome($ctx, $id, (string) ($r->toArray()['outcome'] ?? ''), $this->who())]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}/handled', requirements: ['id' => self::ULID], methods: ['POST'], priority: 45)]
    public function handled(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.worklist');

        return $this->ok(['reminder' => $this->reminders->markHandled($ctx, $id, (string) ($r->toArray()['note'] ?? ''), $this->who())]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}/note', requirements: ['id' => self::ULID], methods: ['POST'], priority: 45)]
    public function note(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.worklist');

        return $this->ok(['reminder' => $this->reminders->addNote($ctx, $id, (string) ($r->toArray()['note'] ?? ''), $this->who())]);
    }

    #[Route('/api/v1/captainremind/reminders/{id}/pause', requirements: ['id' => self::ULID], methods: ['POST'], priority: 45)]
    public function pause(string $id, Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');

        return $this->ok(['reminder' => $this->reminders->setPaused($ctx, $id, !empty($r->toArray()['paused']))]);
    }

    #[Route('/api/v1/captainremind/import', methods: ['POST'], priority: 40)]
    public function import(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.write');
        $b = $r->toArray();
        $rows = is_array($b['rows'] ?? null) ? $b['rows'] : [];
        $mapping = is_array($b['mapping'] ?? null) ? $b['mapping'] : [];

        return $this->ok($this->reminders->import($ctx, (string) ($b['type_id'] ?? ''), $rows, $mapping, !empty($b['dry_run'])));
    }

    // ---- Opt-out list ----

    #[Route('/api/v1/captainremind/suppressions', methods: ['GET'], priority: 40)]
    public function suppressions(): JsonResponse
    {
        $ctx = $this->ctx('captainremind.read');

        return new JsonResponse(['items' => array_map(static fn (array $s): array => [
            'number' => (string) $s['address'],
            'reason' => (string) $s['reason'],
            'source' => (string) $s['source'],
            'created_at' => ReminderService::iso((string) $s['created_at']),
        ], $this->dispatcher->suppressions($ctx))]);
    }

    #[Route('/api/v1/captainremind/suppressions', methods: ['POST'], priority: 40)]
    public function addSuppression(Request $r): JsonResponse
    {
        $ctx = $this->ctx('captainremind.worklist');
        $number = trim((string) ($r->toArray()['number'] ?? ''));
        if (preg_replace('/\D/', '', $number) === '') {
            throw new ValidationException(['number' => ['required']]);
        }
        $this->dispatcher->suppress($ctx, $number, 'staff', 'admin');

        return $this->ok(['ok' => true], 201);
    }

    #[Route('/api/v1/captainremind/suppressions/{number}', requirements: ['number' => '\+?[0-9]{2,20}'], methods: ['DELETE'], priority: 40)]
    public function removeSuppression(string $number): JsonResponse
    {
        $this->dispatcher->unsuppress($this->ctx('captainremind.admin'), $number);

        return $this->ok(['ok' => true]);
    }

    // ---- Insights ----

    #[Route('/api/v1/captainremind/analytics', methods: ['GET'], priority: 40)]
    public function analytics(Request $r): JsonResponse
    {
        return new JsonResponse($this->analytics->report($this->ctx('captainremind.read'), $r->query->all()));
    }

    // ---- helpers ----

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

    /**
     * The editor sends either a full draft or just {type_id}.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function draft(TenantContext $ctx, array $body): array
    {
        if (is_array($body['type'] ?? null)) {
            return $body['type'];
        }
        $id = (string) ($body['type_id'] ?? '');
        if ($id !== '') {
            return $this->types->get($ctx, $id);
        }
        throw new ValidationException(['type' => ['required']]);
    }

    /**
     * Numbers the tenant owns: inbound DIDs, plus the caller ID numbers set on outbound routes.
     *
     * @return list<array{number: string, label: string}>
     */
    private function callerIds(TenantContext $ctx): array
    {
        $out = [];
        try {
            foreach ($this->connection->select('SELECT did, name FROM inbound_routes WHERE tenant_id = ? AND did <> \'\' ORDER BY did', [$ctx->tenantId()]) as $r) {
                $n = preg_replace('/[^0-9+]/', '', (string) $r['did']) ?? '';
                if ($n !== '' && !isset($out[$n])) {
                    $out[$n] = ['number' => $n, 'label' => $n . ' · ' . (string) $r['name']];
                }
            }
            foreach ($this->connection->select('SELECT outbound_cid, name FROM outbound_routes WHERE tenant_id = ? AND outbound_cid IS NOT NULL', [$ctx->tenantId()]) as $r) {
                $n = preg_replace('/[^0-9+]/', '', (string) $r['outbound_cid']) ?? '';
                if ($n !== '' && !isset($out[$n])) {
                    $out[$n] = ['number' => $n, 'label' => $n . ' · ' . (string) $r['name']];
                }
            }
        } catch (\Throwable) {
            return array_values($out);
        }

        return array_values($out);
    }
}
