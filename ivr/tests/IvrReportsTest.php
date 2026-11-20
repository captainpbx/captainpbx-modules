<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Telephony\IvrCallPath;
use Symfony\Component\HttpFoundation\Request;

final class IvrReportsTest extends ApiTestCase
{
    public function testSummaryDigitsFunnelPathAndCradleJoin(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'IVR Reports Co',
            'slug' => 'ivrrep',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $tenantId = (string) $tenant['tenant']['id'];
        $csrf = (string) ($tenant['csrf'] ?? $csrf);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        self::assertResponseIsSuccessful();

        $flowId = Ulid::generate();
        $linked = '1735689600.42';
        $session = 'sess-' . $linked;
        $ctx = TenantContext::forTenant($tenantId);
        /** @var RecordsFactory $factory */
        $factory = static::getContainer()->get(RecordsFactory::class);
        $events = $factory->tenant('ivr_path_events', $ctx);
        $base = [
            'flow_id' => $flowId,
            'flow_version' => '1',
            'call_id' => $linked,
            'linkedid' => $linked,
            'uniqueid' => $linked,
            'session_id' => $session,
            'dest_type' => null,
            'dest_id' => null,
            'left_at' => null,
            'duration_ms' => null,
        ];
        $events->insert(array_merge($base, [
            'seq' => 1,
            'node_id' => 'menu1',
            'node_kind' => 'menu',
            'node_label' => 'Main menu',
            'input' => '',
            'outcome' => 'enter',
            'entered_at' => '2026-09-01 10:00:00',
            'goal_reached' => 0,
        ]));
        $events->insert(array_merge($base, [
            'seq' => 2,
            'node_id' => 'menu1',
            'node_kind' => 'menu',
            'node_label' => 'Main menu',
            'input' => '1',
            'outcome' => 'digit',
            'entered_at' => '2026-09-01 10:00:05',
            'goal_reached' => 0,
        ]));
        $events->insert(array_merge($base, [
            'seq' => 3,
            'node_id' => 'sales',
            'node_kind' => 'destination',
            'node_label' => 'Sales',
            'input' => '',
            'outcome' => 'exit',
            'entered_at' => '2026-09-01 10:00:06',
            'goal_reached' => 1,
        ]));
        $events->insert(array_merge($base, [
            'seq' => 1,
            'session_id' => 'sess-timeout',
            'linkedid' => '1735689600.99',
            'call_id' => '1735689600.99',
            'uniqueid' => '1735689600.99',
            'node_id' => 'menu1',
            'node_kind' => 'menu',
            'node_label' => 'Main menu',
            'input' => 't',
            'outcome' => 'timeout',
            'entered_at' => '2026-09-01 11:00:00',
            'goal_reached' => 0,
        ]));

        $q = 'from=2026-09-01%2000:00:00&to=2026-09-02%2023:59:59';
        $summary = $this->api('GET', '/api/v1/ivr/reports/summary?' . $q);
        self::assertResponseIsSuccessful();
        self::assertSame(2, (int) $summary['summary']['sessions']);
        self::assertSame(2, (int) $summary['summary']['calls']);
        self::assertSame(1, (int) $summary['summary']['digit_presses']);
        self::assertSame(1, (int) $summary['summary']['timeouts']);
        self::assertSame(1, (int) $summary['summary']['goal_sessions']);
        self::assertEqualsWithDelta(0.5, (float) $summary['summary']['goal_rate'], 0.0001);

        $templates = $this->api('GET', '/api/v1/ivr/reports/templates');
        self::assertResponseIsSuccessful();
        $ids = array_column($templates['templates'] ?? [], 'id');
        self::assertContains('overview', $ids);
        self::assertContains('paths', $ids);
        self::assertContains('sessions', $ids);

        $paths = $this->api('GET', '/api/v1/ivr/reports/paths?' . $q);
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($paths['paths']);
        self::assertStringContainsString('Main menu', (string) $paths['paths'][0]['signature']);

        $exits = $this->api('GET', '/api/v1/ivr/reports/exits?' . $q);
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($exits['exits']);

        $timing = $this->api('GET', '/api/v1/ivr/reports/timing?' . $q);
        self::assertResponseIsSuccessful();
        self::assertIsArray($timing['timing']);

        $digits = $this->api('GET', '/api/v1/ivr/reports/digits?' . $q);
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($digits['digits']);
        $inputs = array_column($digits['digits'], 'input');
        self::assertContains('1', $inputs);
        self::assertContains('t', $inputs);

        $funnel = $this->api('GET', '/api/v1/ivr/reports/funnel?' . $q);
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(2, count($funnel['funnel']));

        $sessions = $this->api('GET', '/api/v1/ivr/reports/sessions?' . $q);
        self::assertResponseIsSuccessful();
        self::assertSame(2, (int) $sessions['total']);

        $path = $this->api('GET', '/api/v1/ivr/reports/path?linkedid=' . rawurlencode($linked));
        self::assertResponseIsSuccessful();
        self::assertCount(3, $path['steps']);
        self::assertTrue((bool) $path['steps'][2]['goal_reached']);

        /** @var IvrCallPath $port */
        $port = static::getContainer()->get(IvrCallPath::class);
        $request = Request::create('/');
        $request->attributes->set(CurrentTenant::ATTRIBUTE, $ctx);
        static::getContainer()->get('request_stack')->push($request);
        try {
            $cradle = $port->stepsForLinkedid($linked);
            self::assertCount(3, $cradle);
            self::assertSame('ivr', $cradle[0]['kind']);
            self::assertStringContainsString('Main menu', $cradle[0]['label']);
            self::assertStringContainsString('Pressed 1', $cradle[1]['label']);
        } finally {
            static::getContainer()->get('request_stack')->pop();
        }
    }
}
