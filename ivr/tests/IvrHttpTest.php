<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Dialplan\DialplanManager;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;

final class IvrHttpTest extends ApiTestCase
{
    public function testCreatePublishAndDestinationCatalog(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Acme IVR',
            'slug' => 'acmeivr',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $tenantId = (string) $tenant['tenant']['id'];
        $csrf = (string) ($tenant['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $csrf);

        $created = $this->api('POST', '/api/v1/ivr/flows', [
            'name' => 'Main menu',
            'template' => 'classic_menu',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $flow = $created['flow'];
        self::assertIsArray($flow);
        $flowId = (string) $flow['id'];
        self::assertNotEmpty($flow['graph']['nodes']);
        $csrf = (string) ($created['csrf'] ?? $csrf);

        // Point digit destinations at hangup (already seeded) and publish.
        $graph = $flow['graph'];
        self::assertIsArray($graph);
        foreach ($graph['nodes'] as &$node) {
            if (($node['kind'] ?? '') === 'destination') {
                $node['config'] = [
                    'destination_type' => 'hangup',
                    'destination_id' => null,
                    'destination_arg' => null,
                ];
            }
        }
        unset($node);

        $saved = $this->api('PUT', '/api/v1/ivr/flows/' . $flowId . '/graph', $graph, [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($saved['csrf'] ?? $csrf);

        $published = $this->api('POST', '/api/v1/ivr/flows/' . $flowId . '/publish', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) $published['flow']['has_published']);

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertResponseIsSuccessful();
        $types = array_map(static fn (array $c): string => (string) $c['type'], $catalog['categories'] ?? []);
        self::assertContains('ivr', $types);
        $ivrCat = null;
        foreach ($catalog['categories'] as $category) {
            if ($category['type'] === 'ivr') {
                $ivrCat = $category;
                break;
            }
        }
        self::assertNotNull($ivrCat);
        self::assertSame($flowId, $ivrCat['targets'][0]['id'] ?? null);

        /** @var DialplanManager $dialplan */
        $dialplan = static::getContainer()->get(DialplanManager::class);
        $fragments = $dialplan->fragments();
        $body = $fragments[0]->contents ?? '';
        self::assertStringContainsString('tenant-acmeivr-ivr-' . strtolower($flowId), $body);
        self::assertStringContainsString('UserEvent(CaptainIvrStep', $body);
        self::assertStringContainsString('Tenant: ${CAPTAIN_TENANT_SLUG}', $body);
        self::assertStringContainsString('Outcome: enter', $body);
        self::assertStringContainsString('WaitExten(', $body);
        self::assertStringContainsString('Background(', $body);
        self::assertStringContainsString('Progress()', $body);
        $mainCtx = '[tenant-acmeivr-ivr-' . strtolower($flowId) . ']';
        self::assertGreaterThanOrEqual(2, substr_count($body, $mainCtx));
        self::assertDoesNotMatchRegularExpression(
            '/exten => [0-9*#],1,NoOp\(digit[\s\S]{0,400}exten => n[0-9a-z]+,1,NoOp\(node /',
            $body,
        );

        /** @var DestinationRegistry $dest */
        $dest = static::getContainer()->get(DestinationRegistry::class);
        $ctx = TenantContext::forTenant($tenantId);
        $lines = $dest->compile($ctx, new DestinationRef('ivr', $flowId));
        self::assertSame(['Goto(tenant-acmeivr-ivr-' . strtolower($flowId) . ',s,1)'], $lines);

        $inbound = $this->api('POST', '/api/v1/inbound-routes', [
            'name' => 'Main IVR DID',
            'did' => '4444',
            'destination_type' => 'ivr',
            'destination_id' => $flowId,
            'enabled' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $fragments = $dialplan->fragments();
        $body = $fragments[0]->contents ?? '';
        // Phones reach outside numbers through the Calling Policy gate, which then picks outbound or inbound.
        self::assertStringContainsString("include => tenant-acmeivr-calling-gate\ninclude => tenant-acmeivr-inbound\ninclude => tenant-acmeivr-unmatched", $body);
        self::assertStringContainsString('exten => 4444,1,NoOp(CaptainPBX inbound Main IVR DID)', $body);
        self::assertStringContainsString('Goto(tenant-acmeivr-ivr-' . strtolower($flowId) . ',s,1)', $body);
    }
}
