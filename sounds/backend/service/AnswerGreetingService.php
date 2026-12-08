<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\Modules\Sounds\Events\AnswerGreetingEventConsumer;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TeamDirectory;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class AnswerGreetingService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly PromptLookup $prompts,
        private readonly TeamDirectory $teams,
        private readonly ExtensionLookup $extensions,
        private readonly TenantMediaPaths $paths,
        private readonly MediaConvert $convert,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly AppLogger $log,
        private readonly NotificationCenter $notifications,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();

        return $this->listIn($ctx);
    }

    /** @return list<array{id: string, name: string}> */
    public function teams(): array
    {
        $this->auth('sounds.read');
        $out = [];
        foreach ($this->teams->listTeams() as $team) {
            $out[] = ['id' => (string) $team['id'], 'name' => (string) $team['name']];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalize($payload, []);
        $fields['sort_order'] = $this->nextOrder($ctx);
        $id = $this->factory->tenant('answer_greetings', $ctx)->insert($fields);
        $this->apply->markPending();
        $this->clearGreetingFailedAlert($ctx);

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        $fields = $this->normalize($payload, $old);
        unset($fields['sort_order']);
        $this->factory->tenant('answer_greetings', $ctx)->update($id, $fields);
        $this->apply->markPending();
        $this->clearGreetingFailedAlert($ctx);

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->factory->tenant('answer_greetings', $ctx)->delete($id);
        $this->apply->markPending();
        $this->clearGreetingFailedAlert($ctx);
    }

    /** @param list<string> $ids */
    public function reorder(array $ids): void
    {
        $this->auth('sounds.write');
        $ctx = $this->current->requireTenant();
        $table = $this->factory->tenant('answer_greetings', $ctx);
        $order = 0;
        $seen = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id === '' || isset($seen[$id]) || $table->find($id) === null) {
                continue;
            }
            $table->update($id, ['sort_order' => $order]);
            $seen[$id] = true;
            $order++;
        }
        $leftovers = [];
        foreach ($table->all() as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $leftovers[] = $row;
        }
        usort(
            $leftovers,
            static fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)),
        );
        foreach ($leftovers as $row) {
            $id = (string) ($row['id'] ?? '');
            $table->update($id, ['sort_order' => $order]);
            $seen[$id] = true;
            $order++;
        }
        $this->apply->markPending();
        $this->clearGreetingFailedAlert($ctx);
    }

    /**
     * @return list<array{tenant_slug: string, tenant_id: string, desks: array<string, array{out: string, in: string, pause_out: int, pause_in: int}>}>
     */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $tenantId = (string) $tenant['id'];
            $ctx = TenantContext::forTenant($tenantId);
            $rules = [];
            foreach ($this->listIn($ctx) as $row) {
                $promptId = (string) $row['prompt_id'];
                $path = $this->prompts->playbackPath($ctx, $promptId);
                $ms = $this->prompts->durationMs($ctx, $promptId);
                if ($path !== null && $ms !== null && $ms > AnswerGreetingMatcher::MAX_DURATION_MS) {
                    $path = null;
                    if (!empty($row['enabled'])) {
                        $this->log->warning('sounds', 'answer_greeting.skip', 'Answer greeting skipped; prompt longer than 15 seconds', [
                            'greeting_id' => (string) $row['id'],
                            'prompt_id' => $promptId,
                        ]);
                    }
                } elseif ($path === null && !empty($row['enabled'])) {
                    $this->log->warning('sounds', 'answer_greeting.skip', 'Answer greeting skipped; prompt file missing', [
                        'greeting_id' => (string) $row['id'],
                        'prompt_id' => $promptId,
                    ]);
                }
                $rules[] = [
                    'enabled' => !empty($row['enabled']),
                    'on_outside' => !empty($row['on_outside']),
                    'on_internal' => !empty($row['on_internal']),
                    'audience' => (string) $row['audience'],
                    'team_ids' => is_array($row['team_ids']) ? $row['team_ids'] : [],
                    'path' => $path,
                    'pause_ms' => (int) $row['pause_ms'],
                ];
            }
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'tenant_id' => $tenantId,
                'desks' => AnswerGreetingMatcher::deskMaps(
                    $rules,
                    $this->extensions->numbersByTeam($tenantId),
                    $this->extensions->numbers($tenantId),
                ),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{tenant_slug: string, prompts: array<string, string>}>
     */
    public function compileAgentPicks(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $tenantId = (string) $tenant['id'];
            $ctx = TenantContext::forTenant($tenantId);
            $prompts = [];
            foreach ($this->factory->tenant('prompts', $ctx)->filter([['status', '=', 'ready']], 'name') as $row) {
                if (empty($row['agent_pick'])) {
                    continue;
                }
                $promptId = (string) ($row['id'] ?? '');
                if ($promptId === '' || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $promptId)) {
                    continue;
                }
                $path = $this->prompts->playbackPath($ctx, $promptId);
                $ms = $this->prompts->durationMs($ctx, $promptId);
                if ($path === null || $ms === null || $ms > AnswerGreetingMatcher::MAX_DURATION_MS) {
                    $this->log->warning('sounds', 'agent_pick.skip', 'Agent pick skipped; prompt missing or longer than 15 seconds', [
                        'prompt_id' => $promptId,
                    ]);
                    continue;
                }
                $prompts[$promptId] = $path;
            }
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'prompts' => $prompts,
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        $names = [];
        foreach ($this->prompts->listReady($ctx) as $p) {
            $names[(string) $p['id']] = (string) $p['name'];
        }

        return array_map(
            fn (array $r): array => $this->hydrate($r, $ctx, $names),
            $this->factory->tenant('answer_greetings', $ctx)->filter([], 'sort_order'),
        );
    }

    private function nextOrder(TenantContext $ctx): int
    {
        $max = -1;
        foreach ($this->factory->tenant('answer_greetings', $ctx)->all() as $row) {
            $max = max($max, (int) ($row['sort_order'] ?? 0));
        }

        return $max + 1;
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('answer_greetings', $ctx)->find($id)
            ?? throw new NotFoundException('Answer greeting not found');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function normalize(array $payload, array $old): array
    {
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['Name is required']]);
        }
        $except = isset($old['id']) ? (string) $old['id'] : null;
        foreach ($this->factory->tenant('answer_greetings', $ctx)->where(['name' => $name]) as $row) {
            if ($except !== null && (string) ($row['id'] ?? '') === $except) {
                continue;
            }
            throw new ValidationException(['name' => ['That name is already used']]);
        }
        $promptId = trim((string) ($payload['prompt_id'] ?? $old['prompt_id'] ?? ''));
        if ($promptId === '' || !$this->prompts->exists($ctx, $promptId)) {
            throw new ValidationException(['prompt_id' => ['That message is missing or not ready']]);
        }
        $duration = $this->prompts->durationMs($ctx, $promptId);
        if ($duration === null) {
            $duration = $this->measurePrompt($ctx, $promptId);
        }
        if ($duration === null) {
            throw new ValidationException(['prompt_id' => ['That message is missing or not ready']]);
        }
        if ($duration > AnswerGreetingMatcher::MAX_DURATION_MS) {
            throw new ValidationException(['prompt_id' => ['Message longer than 15 seconds']]);
        }
        $onOutside = array_key_exists('on_outside', $payload)
            ? !empty($payload['on_outside'])
            : !empty($old['on_outside'] ?? true);
        $onInternal = array_key_exists('on_internal', $payload)
            ? !empty($payload['on_internal'])
            : !empty($old['on_internal'] ?? false);
        if (!$onOutside && !$onInternal) {
            throw new ValidationException(['plays_on' => ['Choose outside calls or calls to other desks']]);
        }
        $audience = strtolower(trim((string) ($payload['audience'] ?? $old['audience'] ?? 'all')));
        if ($audience !== 'teams') {
            $audience = 'all';
        }
        $teamIds = $payload['team_ids'] ?? $old['team_ids'] ?? [];
        if (!is_array($teamIds)) {
            $teamIds = [];
        }
        $cleanTeams = [];
        foreach ($teamIds as $teamId) {
            $teamId = trim((string) $teamId);
            if ($teamId === '') {
                continue;
            }
            $found = $this->teams->findTeam($teamId);
            if ($found === null) {
                throw new ValidationException(['team_ids' => ['Unknown team']]);
            }
            $id = (string) $found['id'];
            $cleanTeams[$id] = $id;
        }
        if ($audience === 'teams' && $cleanTeams === []) {
            throw new ValidationException(['team_ids' => ['Choose at least one team']]);
        }
        $pause = (int) ($payload['pause_ms'] ?? $old['pause_ms'] ?? 500);
        $pause = max(0, min(3000, $pause));
        $enabled = array_key_exists('enabled', $payload)
            ? !empty($payload['enabled'])
            : !empty($old['enabled'] ?? true);

        return [
            'name' => $name,
            'enabled' => $enabled ? 1 : 0,
            'prompt_id' => $promptId,
            'on_outside' => $onOutside ? 1 : 0,
            'on_internal' => $onInternal ? 1 : 0,
            'audience' => $audience,
            'team_ids_json' => $cleanTeams === [] ? null : json_encode(array_values($cleanTeams), JSON_THROW_ON_ERROR),
            'pause_ms' => $pause,
        ];
    }

    private function measurePrompt(TenantContext $ctx, string $promptId): ?int
    {
        $dir = $this->paths->promptsDir($ctx->tenantId(), $promptId);
        $path = $dir . '/prompt.wav';
        if (!is_file($path)) {
            return null;
        }
        $ms = $this->convert->wavDurationMs($path);
        if ($ms !== null) {
            $this->factory->tenant('prompts', $ctx)->update($promptId, ['duration_ms' => $ms]);
        }

        return $ms;
    }

    /** @param array<string, mixed> $row @param array<string, string>|null $promptNames */
    private function hydrate(array $row, TenantContext $ctx, ?array $promptNames = null): array
    {
        unset($row['tenant_id']);
        foreach (['enabled', 'on_outside', 'on_internal'] as $b) {
            $row[$b] = !empty($row[$b]);
        }
        $row['sort_order'] = (int) ($row['sort_order'] ?? 0);
        $row['pause_ms'] = (int) ($row['pause_ms'] ?? 500);
        $teams = $row['team_ids_json'] ?? null;
        if (is_string($teams) && $teams !== '') {
            $decoded = json_decode($teams, true);
            $teams = is_array($decoded) ? $decoded : [];
        }
        $row['team_ids'] = [];
        if (is_array($teams)) {
            foreach ($teams as $id) {
                $row['team_ids'][] = strtoupper((string) $id);
            }
        }
        unset($row['team_ids_json']);
        if ($promptNames === null) {
            $promptNames = [];
            foreach ($this->prompts->listReady($ctx) as $p) {
                $promptNames[(string) $p['id']] = (string) $p['name'];
            }
        }
        $row['prompt_name'] = $promptNames[(string) $row['prompt_id']] ?? 'Missing prompt';

        return $row;
    }

    private function clearGreetingFailedAlert(TenantContext $ctx): void
    {
        $this->notifications->dismissByDedupeKey(AnswerGreetingEventConsumer::failDedupeKey($ctx->tenantId()));
    }

    private function auth(string $permission): void
    {
        $identity = $this->session->requireIdentity();
        $alts = match ($permission) {
            'sounds.read' => ['sounds.read', 'prompts.read', 'announcements.read'],
            'sounds.write', 'sounds.admin' => ['sounds.write', 'sounds.admin', 'prompts.write', 'prompts.admin', 'announcements.write'],
            default => [$permission],
        };
        foreach ($alts as $alt) {
            if ($this->authorizer->can($identity, $alt)) {
                return;
            }
        }
        $this->authorizer->authorize($identity, $permission);
    }
}
