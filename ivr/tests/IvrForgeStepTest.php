<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\Tests\Support\ApiTestCase;

/** Scripts from Captain Forge as steps in an IVR. */
final class IvrForgeStepTest extends ApiTestCase
{
    public function testTheAnswerPicksTheLineAndSharingIsKept(): void
    {
        $this->installModule('captainforge');
        $this->installModule('ivr');
        $this->createPlatformAdmin();
        $csrf = (string) ($this->login('admin', 'correct-horse-battery')['csrf'] ?? $this->csrfToken());
        $acme = (string) $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme'], [], $csrf)['tenant']['id'];
        $bolt = (string) $this->api('POST', '/api/v1/tenants', ['name' => 'Bolt', 'slug' => 'bolt'], [], $csrf)['tenant']['id'];
        $script = ['name' => 'Check customer', 'way' => 'web', 'settings' => ['url' => 'https://crm.example.com/find?phone={caller}'], 'results' => ['vip', 'normal'], 'everyone' => false, 'organizations' => [$acme]];
        $id = (string) $this->api('POST', '/api/v1/captainforge/agi', $script, [], $csrf)['id'];
        self::assertResponseIsSuccessful();

        $csrf = (string) ($this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $bolt], [], $csrf)['csrf'] ?? $csrf);
        self::assertSame([], $this->api('GET', '/api/v1/ivr/steps')['steps']);
        [$flow, $ask, $graph] = $this->flow($id, $csrf);
        $this->api('PUT', "/api/v1/ivr/flows/{$flow}/graph", $graph, [], $csrf);
        self::assertStringContainsString('step_unknown:' . $ask, json_encode($this->api('POST', "/api/v1/ivr/flows/{$flow}/publish", [], [], $csrf)) ?: '');

        $csrf = (string) ($this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $acme], [], $csrf)['csrf'] ?? $csrf);
        self::assertSame([['kind' => 'agi', 'id' => $id, 'name' => 'Check customer', 'results' => ['vip', 'normal'], 'asks' => false]], $this->api('GET', '/api/v1/ivr/steps')['steps']);
        [$flow, $ask, $graph] = $this->flow($id, $csrf);
        $noElse = ['edges' => array_values(array_filter($graph['edges'], static fn (array $e): bool => $e['match_key'] !== 'else'))] + $graph;
        $this->api('PUT', "/api/v1/ivr/flows/{$flow}/graph", $noElse, [], $csrf);
        self::assertStringContainsString('step_without_else:' . $ask, json_encode($this->api('POST', "/api/v1/ivr/flows/{$flow}/publish", [], [], $csrf)) ?: '');
        $this->api('PUT', "/api/v1/ivr/flows/{$flow}/graph", $graph, [], $csrf);
        self::assertResponseIsSuccessful();
        $saved = $this->api('POST', "/api/v1/ivr/flows/{$flow}/publish", [], [], $csrf)['flow']['graph'];
        self::assertResponseIsSuccessful();
        $config = array_column($saved['nodes'], 'config', 'id')[$ask];
        self::assertSame(['is:VIP', 'sw:90', 'bt:1:99'], $config['rules']);

        $dialplan = $this->dialplan();
        $context = 'captain-forge-' . strtolower($id);
        self::assertStringContainsString("[{$context}]\nexten => run,1,Set(CAPTAIN_STEP_STATE=failed)", $dialplan);
        self::assertStringContainsString("GosubIf(\$[\${DIALPLAN_EXISTS({$context},run,1)}]?{$context},run,1)", $dialplan);
        $to = static fn (string $key): string => 'n' . strtolower((string) array_column($graph['edges'], 'to_node_id', 'match_key')[$key]) . ',1';
        self::assertStringContainsString('"${CAPTAIN_STEP_STATE}" != "ok"]?' . $to('else'), $dialplan);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STEP_WORD}" = "xvip"]?' . $to('is:VIP'), $dialplan);
        self::assertStringContainsString('GotoIf($["${CAPTAIN_STEP_WORD:0:3}" = "x90"]?' . $to('sw:90'), $dialplan);
        self::assertStringContainsString('0${CAPTAIN_STEP_NUMBER} >= 1 & 0${CAPTAIN_STEP_NUMBER} <= 99]?' . $to('bt:1:99'), $dialplan);
        self::assertStringContainsString('DIALPLAN_EXISTS(tenant-acme-queues,${CAPTAIN_STEP_RESULT},1)', $dialplan);

        // In use: it cannot be deleted, nor taken away from the organization that uses it.
        $no = $this->api('DELETE', '/api/v1/captainforge/agi/' . $id, [], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('IVR: F (Acme)', json_encode($no) ?: '');
        $this->api('PUT', '/api/v1/captainforge/agi/' . $id, ['version' => 1, 'organizations' => [$bolt]] + $script, [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $this->api('PUT', '/api/v1/captainforge/agi/' . $id, ['version' => 1, 'everyone' => true] + $script, [], $csrf);
        self::assertResponseIsSuccessful();

        $this->api('PUT', "/api/v1/ivr/flows/{$flow}/graph", ['edges' => [['from_node_id' => $ask, 'to_node_id' => $graph['nodes'][1]['id'], 'match_key' => 'is:a,b)']]] + $graph, [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    /** @return array{string, string, array<string, mixed>} */
    private function flow(string $script, string $csrf): array
    {
        $flow = (string) $this->api('POST', '/api/v1/ivr/flows', ['name' => 'F', 'template' => 'blank'], [], $csrf)['flow']['id'];
        $ask = Ulid::generate();
        $nodes = [['id' => $ask, 'kind' => 'agi', 'label' => 'Check', 'config' => ['step_id' => $script, 'rules' => ['is:VIP', 'sw:90', 'nonsense', 'bt:1:99'], 'dial_number' => true]]];
        $edges = [];
        foreach (['is:VIP', 'sw:90', 'bt:1:99', 'else'] as $key) {
            $end = Ulid::generate();
            $nodes[] = ['id' => $end, 'kind' => 'hangup', 'label' => 'End', 'config' => []];
            $edges[] = ['from_node_id' => $ask, 'to_node_id' => $end, 'match_key' => $key];
        }

        return [$flow, $ask, ['entry_node_id' => $ask, 'nodes' => $nodes, 'edges' => $edges]];
    }

    private function dialplan(): string
    {
        foreach (static::getContainer()->get(ConfigurationManager::class)->generate() as $fragment) {
            if ($fragment->filename === 'extensions_captain.conf') {
                return $fragment->contents;
            }
        }

        return '';
    }
}
