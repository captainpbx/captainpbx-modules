<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\Modules\Ivr\Config\IvrDialplanProvider;
use CaptainPbx\Tests\Support\ApiTestCase;

final class IvrAiStepTest extends ApiTestCase
{
    public function testTheAgentsFallbackIsUsedUnlessTheStepHasItsOwnPath(): void
    {
        $modules = static::getContainer()->get(ModuleManager::class);
        foreach (['ivr', 'captainai'] as $m) {
            if (!$modules->isEnabled($m)) {
                try {
                    $modules->install($m);
                } catch (\Throwable) {
                    $modules->enable($m);
                }
            }
        }
        $this->createPlatformAdmin();
        $csrf = (string) ($this->login('admin', 'correct-horse-battery')['csrf'] ?? $this->csrfToken());
        $tenant = (string) $this->api('POST', '/api/v1/tenants', ['name' => 'Ai ivr', 'slug' => 'aiivr'], [], $csrf)['tenant']['id'];
        $this->api('PUT', '/api/v1/captainai/platform/entitlements/' . $tenant, ['entitled' => true, 'transcription_minutes' => 0, 'voice_agent_minutes' => 0, 'hard_cap' => true], [], $csrf);
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant], [], $csrf);
        $csrf = (string) ($sel['csrf'] ?? $csrf);
        $agent = $this->api('POST', '/api/v1/captainai/tenant/agents', ['name' => 'Front', 'prompt' => 'Help', 'fallback' => ['type' => 'hangup']], [], $csrf);
        self::assertResponseStatusCodeSame(201, json_encode($agent) ?: '');
        $agentId = (string) $agent['agent']['id'];
        $flow = (string) $this->api('POST', '/api/v1/ivr/flows', ['name' => 'F', 'template' => 'classic_menu'], [], $csrf)['flow']['id'];
        [$ai, $play, $end] = [Ulid::generate(), Ulid::generate(), Ulid::generate()];
        $graph = [
            'entry_node_id' => $ai,
            'nodes' => [
                ['id' => $ai, 'kind' => 'ai', 'label' => 'AI', 'config' => ['destination_id' => $agentId]],
                ['id' => $play, 'kind' => 'play', 'label' => 'Sorry', 'config' => []],
                ['id' => $end, 'kind' => 'hangup', 'label' => 'End', 'config' => []],
            ],
            'edges' => [['from_node_id' => $play, 'to_node_id' => $end, 'match_key' => 'next']],
        ];
        $publish = function (array $edges) use ($flow, $graph, $csrf): array {
            $graph['edges'] = [...$graph['edges'], ...$edges];
            $this->api('PUT', '/api/v1/ivr/flows/' . $flow . '/graph', $graph, [], $csrf);
            self::assertResponseIsSuccessful();

            return $this->api('POST', '/api/v1/ivr/flows/' . $flow . '/publish', [], [], $csrf);
        };
        $publish([]);
        self::assertResponseIsSuccessful();
        $ctx = 'tenant-aiivr-ai-' . strtolower($agentId);
        $plain = $this->dialplan();
        self::assertStringContainsString("Set(CAPTAIN_AI_ELSE=)\n", $plain);
        self::assertStringContainsString('GotoIf($[${DIALPLAN_EXISTS(' . $ctx . ',fallback,1)}]?' . $ctx . ',fallback,1)', $plain);
        self::assertStringContainsString('"blocked"]?' . $ctx . ',blocked,1)', $plain);
        // It is in use, so it stays.
        $no = $this->api('DELETE', '/api/v1/captainai/tenant/agents/' . $agentId, [], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('IVR: F', json_encode($no) ?: '');
        $graph['edges'] = [['from_node_id' => $play, 'to_node_id' => $ai, 'match_key' => 'next']];
        $this->api('PUT', '/api/v1/ivr/flows/' . $flow . '/graph', ['edges' => [...$graph['edges'], ['from_node_id' => $ai, 'to_node_id' => $play, 'match_key' => 'else']]] + $graph, [], $csrf);
        self::assertStringContainsString('ai_else_loop', json_encode($this->api('POST', '/api/v1/ivr/flows/' . $flow . '/publish', [], [], $csrf)) ?: '');

        $publish([['from_node_id' => $ai, 'to_node_id' => $play, 'match_key' => 'else']]);
        self::assertResponseIsSuccessful();
        // Deleting the agent later must not change what the step does: it checks on every call.
        $before = $this->dialplan();
        static::getContainer()->get(RecordsFactory::class)->tenant('captainai_agents', TenantContext::forTenant($tenant))->delete($agentId);
        $after = $this->dialplan();
        self::assertSame($before, $after);
        self::assertStringContainsString('GosubIf($[${DIALPLAN_EXISTS(tenant-aiivr-ai-' . strtolower($agentId) . ',run,1)}]?', $after);
        self::assertMatchesRegularExpression('/Set\(CAPTAIN_AI_ELSE=[^,)]+,n' . strtolower($play) . ',1\)/', $after);
        self::assertStringContainsString(' same => n,Goto(n' . strtolower($play) . ",1)\n same => n,Hangup()", $after);
    }

    private function dialplan(): string
    {
        return implode("\n", array_map(static fn ($f): string => $f->contents, static::getContainer()->get(IvrDialplanProvider::class)->fragments()));
    }
}
