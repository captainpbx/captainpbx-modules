<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\CaptainCore\Cache\MemorySharedStore;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Module\ModuleManager;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Presence\MemoryPresenceBus;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\Modules\CaptainConnect\Config\ConnectDialplan;
use CaptainPbx\Modules\CaptainConnect\Events\ConnectEventConsumer;
use CaptainPbx\Modules\CaptainConnect\Service\ConnectSettings;
use CaptainPbx\Modules\CaptainConnect\Service\DeliveryRunner;
use CaptainPbx\Modules\CaptainConnect\Service\EventStore;
use CaptainPbx\Modules\CaptainConnect\Service\FlowService;
use CaptainPbx\Modules\CaptainConnect\Service\SigningSecrets;
use CaptainPbx\Modules\CaptainConnect\Service\WebhookSender;
use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\Yaml\Yaml;

/** Records what would be sent and answers with whatever the test queued. */
final class RecordingSender extends WebhookSender
{
    /** @var list<array{url: string, secret: string, event: array<string, mixed>, prev: ?string, timeout: int}> */
    public array $sent = [];

    /** @var list<array{ok: bool, http_code: int, latency_ms: int, error: string, body: string}> */
    public array $replies = [];

    public function send(string $url, string $secret, array $event, ?string $previousSecret = null, int $timeoutMs = self::TIMEOUT_MS): array
    {
        $this->sent[] = ['url' => $url, 'secret' => $secret, 'event' => $event, 'prev' => $previousSecret, 'timeout' => $timeoutMs];

        return array_shift($this->replies) ?? ['ok' => true, 'http_code' => 200, 'latency_ms' => 12, 'error' => '', 'body' => ''];
    }
}

final class CaptainConnectTest extends ApiTestCase
{
    private string $csrf = '';
    private string $tenantId = '';
    private string $slug = 'connect-lab';

    protected function setUp(): void
    {
        parent::setUp();
        $modules = static::getContainer()->get(ModuleManager::class);
        foreach (['apitokens', 'cdr', 'captainconnect'] as $m) {
            if (!$modules->isEnabled($m)) {
                try {
                    $modules->install($m);
                } catch (\Throwable) {
                    $modules->enable($m);
                }
            }
        }
    }

    public function testConnectAnAppGivesAKeyOnceWithOnlyTheChosenAbilities(): void
    {
        $this->lab();

        $bad = $this->call('POST', '/api/v1/connect/apps', ['name' => '', 'abilities' => [], 'webhook_url' => 'ftp://x']);
        self::assertResponseStatusCodeSame(422);
        $fields = $bad['fields'] ?? $bad['errors'] ?? [];
        self::assertArrayHasKey('name', $fields);
        self::assertArrayHasKey('abilities', $fields);
        self::assertArrayHasKey('webhook_url', $fields);

        $r = $this->call('POST', '/api/v1/connect/apps', ['name' => 'Our CRM', 'purpose' => 'crm', 'abilities' => ['events', 'lookup'], 'webhook_url' => 'https://crm.example.test/hook']);
        self::assertResponseStatusCodeSame(201);
        $secret = (string) $r['credentials']['signing_secret'];
        self::assertStringStartsWith('whsec_', $secret);
        self::assertNotEmpty($r['credentials']['access_token']);
        self::assertSame(['events', 'lookup'], $r['app']['abilities']);

        // Stored encrypted; the list never shows the key or secret again.
        $row = $this->apps()->find((string) $r['app']['id']);
        self::assertNotSame($secret, (string) $row['secret']);
        self::assertSame($secret, static::getContainer()->get(SigningSecrets::class)->open((string) $row['secret']));
        $list = json_encode($this->call('GET', '/api/v1/connect/apps')) ?: '';
        self::assertStringNotContainsString($secret, $list);
        self::assertStringNotContainsString((string) $r['credentials']['access_token'], $list);

        // The key works and is limited to what was chosen.
        $token = (string) $r['credentials']['access_token'];
        $me = $this->bearer('GET', '/api/v1/connect/me', $token);
        self::assertSame('Our CRM', $me['app']['name']);
        self::assertTrue($me['can']['events']);
        self::assertFalse($me['can']['calls']);
        $this->bearer('GET', '/api/v1/connect/calls', $token);
        self::assertResponseStatusCodeSame(403);
        $this->bearer('GET', '/api/v1/connect/event-types', $token);
        self::assertResponseIsSuccessful();

        // A new key replaces the old one at once.
        $this->relogin();
        $rot = $this->call('POST', '/api/v1/connect/apps/' . $r['app']['id'] . '/rotate', []);
        self::assertNull($rot['credentials']['signing_secret']);
        $this->bearer('GET', '/api/v1/connect/me', $token);
        self::assertResponseStatusCodeSame(401);
        $this->bearer('GET', '/api/v1/connect/me', (string) $rot['credentials']['access_token']);
        self::assertResponseIsSuccessful();

        // Changing abilities says a new key is needed.
        $this->relogin();
        $u = $this->call('PUT', '/api/v1/connect/apps/' . $r['app']['id'], ['abilities' => ['events', 'calls']]);
        self::assertTrue($u['abilities_changed'] ?? false);
    }

    public function testCallEventsAreStoredMaskedSignedRetriedAndReadableAfterADisconnect(): void
    {
        $this->lab();
        $r = $this->call('POST', '/api/v1/connect/apps', ['name' => 'Recorder', 'abilities' => ['events'], 'webhook_url' => 'https://rec.example.test/hook', 'mask_numbers' => true]);
        $appId = (string) $r['app']['id'];
        $secret = (string) $r['credentials']['signing_secret'];
        $ctx = TenantContext::forTenant($this->tenantId);

        $consumer = static::getContainer()->get(ConnectEventConsumer::class);
        $consumer->consume($this->cel('call.started', ['uniqueid' => '1763600000.101', 'linkedid' => '1763600000.101', 'cid_num' => '07700900123', 'exten' => '1001', 'channel' => 'PJSIP/trunk-0001', 'context' => 'tenant-' . $this->slug . '-from-pstn']));
        $consumer->consume($this->cel('call.answered', ['uniqueid' => '1763600000.102', 'linkedid' => '1763600000.101', 'channel' => 'PJSIP/1001@x.example.test-0002']));
        // Internal-only events are not published.
        $consumer->consume($this->cel('call.bridge_enter', ['uniqueid' => '1', 'linkedid' => '1763600000.101']));
        $consumer->consume($this->cel('call.linked_end', ['uniqueid' => '1763600000.101', 'linkedid' => '1763600000.101']));

        $events = static::getContainer()->get(RecordsFactory::class)->tenant('captainconnect_events', $ctx)->filter([], 'id');
        self::assertSame(['call.started', 'call.answered', 'call.ended'], array_column($events, 'type'));
        self::assertSame([1, 2, 3], array_map('intval', array_column($events, 'seq')));

        // Live stream got the masked copy.
        $live = array_values(array_filter(static::getContainer()->get(MemoryPresenceBus::class)->publishedFor($this->tenantId), static fn (array $p): bool => ($p['topic'] ?? '') === 'connect.event'));
        self::assertSame([$appId], $live[0]['app_ids']);
        self::assertSame('•••••••0123', $live[0]['event']['data']['from']);

        $sender = new RecordingSender();
        $runner = $this->runner($sender);
        $now = time();
        $runner->clock = static fn (): int => $now;
        $sender->replies = [['ok' => false, 'http_code' => 500, 'latency_ms' => 30, 'error' => '', 'body' => '']];
        $res = $runner->deliver($ctx);
        self::assertSame(['sent' => 0, 'failed' => 1], $res, 'After one failure the rest of that app waits, in order.');
        self::assertSame($secret, $sender->sent[0]['secret']);
        self::assertSame('•••••••0123', $sender->sent[0]['event']['data']['from']);
        $app = $this->apps()->find($appId);
        self::assertNotNull($app['failing_since']);
        self::assertSame('HTTP 500', $app['last_error']);

        // Nothing is due until the first retry gap has passed; then everything goes in order.
        self::assertSame(['sent' => 0, 'failed' => 0], $runner->deliver($ctx));
        $runner->clock = static fn (): int => $now + DeliveryRunner::RETRY[0] + 1;
        self::assertSame(['sent' => 3, 'failed' => 0], $runner->deliver($ctx));
        self::assertSame(['call.started', 'call.answered', 'call.ended'], array_map(static fn (array $s): string => $s['event']['type'], array_slice($sender->sent, 1)));
        self::assertNull($this->apps()->find($appId)['failing_since']);

        // Signatures follow the standard scheme.
        $body = (string) json_encode($sender->sent[1]['event'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sig = WebhookSender::sign($secret, (string) $sender->sent[1]['event']['id'], '1763600000', $body);
        self::assertSame('v1,' . base64_encode(hash_hmac('sha256', $sender->sent[1]['event']['id'] . '.1763600000.' . $body, (string) base64_decode(substr($secret, 6)), true)), $sig);

        // After a disconnect the app reads what it missed.
        $token = (string) $r['credentials']['access_token'];
        $first = $this->bearer('GET', '/api/v1/connect/events', $token);
        self::assertCount(3, $first['events']);
        $after = $this->bearer('GET', '/api/v1/connect/events?after=' . $first['events'][0]['id'], $token);
        self::assertSame(['call.answered', 'call.ended'], array_column($after['events'], 'type'));
        self::assertSame('•••••••0123', $first['events'][0]['data']['from']);

        // Another organization sees none of it.
        $this->relogin();
        $this->switchTenant('Other Org', 'connect-other');
        $o = $this->call('POST', '/api/v1/connect/apps', ['name' => 'Other', 'abilities' => ['events']]);
        $theirs = $this->bearer('GET', '/api/v1/connect/events', (string) $o['credentials']['access_token']);
        self::assertSame([], $theirs['events']);
        $this->bearer('GET', '/api/v1/connect/apps', (string) $o['credentials']['access_token']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAppFailingForThreeDaysIsTurnedOffWithAnAlert(): void
    {
        $this->lab();
        $r = $this->call('POST', '/api/v1/connect/apps', ['name' => 'Broken', 'abilities' => ['events'], 'webhook_url' => 'https://down.example.test/hook']);
        $appId = (string) $r['app']['id'];
        $ctx = TenantContext::forTenant($this->tenantId);
        static::getContainer()->get(ConnectEventConsumer::class)->consume($this->cel('call.linked_end', ['uniqueid' => '1.1', 'linkedid' => '1.1']));
        $sender = new RecordingSender();
        $runner = $this->runner($sender);
        $start = time();
        $runner->clock = static fn (): int => $start;
        $sender->replies = array_fill(0, 20, ['ok' => false, 'http_code' => 0, 'latency_ms' => 3000, 'error' => 'Could not connect', 'body' => '']);
        $runner->deliver($ctx);
        $this->apps()->update($appId, ['failing_since' => gmdate('Y-m-d H:i:s', $start - DeliveryRunner::DISABLE_AFTER - 10)]);
        $runner->clock = static fn (): int => $start + 10;
        $runner->deliver($ctx);
        $app = $this->apps()->find($appId);
        self::assertSame(0, (int) $app['enabled']);
        $titles = array_column(static::getContainer()->get(NotificationCenter::class)->listForWorkspace(null, $this->tenantId, 20), 'title');
        self::assertContains('Captain Connect app turned off: Broken', $titles);
    }

    public function testCallFlowsBecomeDestinationsWithSafeFallbacks(): void
    {
        $this->lab();
        $app = $this->call('POST', '/api/v1/connect/apps', ['name' => 'IVR brain', 'abilities' => ['events']])['app'];

        $bad = $this->call('POST', '/api/v1/connect/flows', ['kind' => 'talk', 'name' => 'Bot', 'app_id' => $app['id'], 'url' => 'https://x.example.test', 'next_type' => 'nope']);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('url', $bad['fields'] ?? $bad['errors'] ?? []);

        $flow = $this->call('POST', '/api/v1/connect/flows', ['kind' => 'flow', 'name' => 'Front door', 'app_id' => $app['id'], 'url' => 'https://brain.example.test/call', 'next_type' => 'hangup'])['flow'];
        self::assertResponseStatusCodeSame(201);
        $talk = $this->call('POST', '/api/v1/connect/flows', ['kind' => 'talk', 'name' => 'Voice assistant', 'app_id' => $app['id'], 'url' => 'wss://brain.example.test/audio', 'next_type' => 'hangup'])['flow'];

        $catalog = $this->call('GET', '/api/v1/destinations/catalog');
        $types = array_column($catalog['categories'] ?? $catalog, 'type');
        self::assertContains('connect_flow', $types);
        self::assertContains('connect_talk', $types);

        $ctx = TenantContext::forTenant($this->tenantId);
        $plan = static::getContainer()->get(ConnectDialplan::class)->build($ctx, $this->slug);
        $context = 'cx-' . $this->slug . '-flow-' . strtolower((string) $flow['id']);
        self::assertArrayHasKey($context, $plan);
        self::assertStringContainsString('X-Captain-Local: ', $plan[$context]);
        self::assertStringContainsString('(next),NoOp', $plan[$context]);
        self::assertStringContainsString('TryExec(AudioSocket(${CXS},127.0.0.1:9093))', $plan['cx-' . $this->slug . '-talk-' . strtolower((string) $talk['id'])]);

        $sender = new RecordingSender();
        $flows = new FlowService(
            static::getContainer()->get(RecordsFactory::class),
            static::getContainer()->get(DestinationRegistry::class),
            $sender,
            static::getContainer()->get(PromptLookup::class),
            static::getContainer()->get(SigningSecrets::class),
        );
        $ask = fn (array $reply): array => (function () use ($sender, $flows, $ctx, $flow, $reply): array {
            $sender->replies = [$reply];

            return $flows->ask($ctx, (string) $flow['id'], ['call_id' => '1.1', 'from' => '0770', 'to' => '200', 'digits' => '', 'step' => 1]);
        })();
        $ok = static fn (string $body): array => ['ok' => true, 'http_code' => 200, 'latency_ms' => 5, 'error' => '', 'body' => $body];
        self::assertSame(['action' => 'transfer', 'name' => 'Acme', 'to' => '1002'], $ask($ok('{"action":"transfer","to":"1002","caller_name":"Acme"}')));
        self::assertSame('continue', $ask($ok('{"action":"transfer","to":"1002;Hangup"}'))['action'], 'Unsafe numbers fall back.');
        self::assertSame('continue', $ask($ok('not json'))['action']);
        self::assertSame('continue', $ask(['ok' => false, 'http_code' => 0, 'latency_ms' => 3000, 'error' => 'timeout', 'body' => ''])['action']);
        self::assertSame(['action' => 'talk', 'name' => '', 'talk' => (string) $talk['id']], $ask($ok('{"action":"talk","live_audio":"Voice assistant"}')));
        self::assertSame(3000, $sender->sent[0]['timeout']);
        self::assertSame('call.flow', $sender->sent[0]['event']['type']);
        self::assertSame(['action' => 'transfer', 'name' => 'VIP', 'to' => '1002'], FlowService::lookupStep(['caller_name' => 'VIP', 'route_to' => '1002']));

        // The phone system's endpoint only answers to this server with the right key.
        $key = static::getContainer()->get(ConnectSettings::class)->localKey($ctx);
        $url = '/api/v1/connect/internal/ask?tenant=' . $this->tenantId . '&flow=' . $flow['id'] . '&step=1';
        $this->client->request('GET', $url, [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_CAPTAIN_LOCAL' => $key]);
        self::assertSame('continue', json_decode((string) $this->client->getResponse()->getContent(), true)['action']);
        $this->client->request('GET', $url, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_CAPTAIN_LOCAL' => 'wrong']);
        self::assertSame('continue', json_decode((string) $this->client->getResponse()->getContent(), true)['action']);
        $this->client->request('GET', '/api/v1/connect/internal/stream?tenant=' . $this->tenantId . '&flow=' . $talk['id'], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_CAPTAIN_LOCAL' => $key]);
        $session = (string) $this->client->getResponse()->getContent();
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $session);
        $prepared = static::getContainer()->get(MemorySharedStore::class)->get('connect-media:' . $session);
        self::assertSame('wss://brain.example.test/audio', $prepared['url']);
        self::assertStringStartsWith('v1,', $prepared['headers']['webhook-signature']);
        self::assertArrayNotHasKey('secret', $prepared);
    }

    public function testCallControlOnlyTouchesThisOrganizationsCalls(): void
    {
        $this->lab();
        $r = $this->call('POST', '/api/v1/connect/apps', ['name' => 'Dialer', 'abilities' => ['calls']]);
        $token = (string) $r['credentials']['access_token'];
        $ami = static::getContainer()->get(FakeAmiClient::class);

        $this->bearer('POST', '/api/v1/connect/calls', $token, ['from' => '9999', 'to' => '0770']);
        self::assertResponseStatusCodeSame(422);
        $this->bearer('POST', '/api/v1/connect/calls', $token, ['from' => '1001', 'to' => '07700 900123'], ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        self::assertResponseStatusCodeSame(202);
        $this->bearer('POST', '/api/v1/connect/calls', $token, ['from' => '1001', 'to' => '07700 900123'], ['HTTP_IDEMPOTENCY_KEY' => 'k1']);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertCount(1, $ami->dialplanOriginates);
        $domain = (string) static::getContainer()->get(\CaptainPbx\CaptainCore\Tenancy\TenantLookup::class)->sipDomain($this->tenantId);
        self::assertSame('PJSIP/1001@' . $domain, $ami->dialplanOriginates[0]['channel']);
        self::assertSame('tenant-' . $this->slug . '-from-internal', $ami->dialplanOriginates[0]['context']);
        self::assertSame('07700900123', $ami->dialplanOriginates[0]['exten']);

        $ami->coreChannels = [
            ['channel' => 'PJSIP/1001@' . $domain . '-00000001', 'endpoint' => null, 'state' => 'Up', 'caller_number' => '1001', 'caller_name' => '', 'connected_number' => '0770', 'connected_name' => '', 'context' => 'tenant-' . $this->slug . '-extensions', 'exten' => '1001', 'duration' => 30, 'uniqueid' => '5.1', 'linkedid' => '5.1'],
            ['channel' => 'PJSIP/trunk-00000002', 'endpoint' => null, 'state' => 'Up', 'caller_number' => '0770', 'caller_name' => '', 'connected_number' => '1001', 'connected_name' => '', 'context' => 'tenant-' . $this->slug . '-outbound', 'exten' => '0770', 'duration' => 30, 'uniqueid' => '5.2', 'linkedid' => '5.1'],
            ['channel' => 'PJSIP/1001@someone-else.captain-00000009', 'endpoint' => null, 'state' => 'Up', 'caller_number' => '1001', 'caller_name' => '', 'connected_number' => '', 'connected_name' => '', 'context' => 'tenant-someone-else-extensions', 'exten' => '1001', 'duration' => 3, 'uniqueid' => '9.1', 'linkedid' => '9.1'],
        ];
        $live = $this->bearer('GET', '/api/v1/connect/calls', $token);
        self::assertSame(['5.1'], array_column($live['calls'], 'call_id'));
        self::assertCount(2, $live['calls'][0]['legs']);

        $this->bearer('POST', '/api/v1/connect/calls/9.1/hangup', $token);
        self::assertResponseStatusCodeSame(404);
        $this->bearer('POST', '/api/v1/connect/calls/5.1/transfer', $token, ['to' => '1002']);
        self::assertResponseStatusCodeSame(202);
        self::assertSame('tenant-' . $this->slug . '-transfer', end($ami->redirects)['context']);
        $this->bearer('POST', '/api/v1/connect/calls/5.1/hangup', $token, ['leg_id' => '5.2']);
        self::assertSame(['Hangup'], array_column(array_slice($ami->actions, -1), 'action'));
        self::assertSame('PJSIP/trunk-00000002', end($ami->actions)['fields']['Channel']);
    }

    public function testEveryDeveloperRouteIsInTheOpenApiReference(): void
    {
        $spec = Yaml::parseFile(dirname(__DIR__) . '/docs/openapi.yaml');
        self::assertSame('3.1.0', $spec['openapi']);
        $missing = [];
        foreach (glob(dirname(__DIR__) . '/backend/http/*Controller.php') ?: [] as $file) {
            $class = 'CaptainPbx\\Modules\\CaptainConnect\\Http\\' . basename($file, '.php');
            foreach ((new \ReflectionClass($class))->getMethods() as $m) {
                foreach ($m->getAttributes(\Symfony\Component\Routing\Attribute\Route::class) as $a) {
                    $args = $a->getArguments();
                    $path = (string) ($args['path'] ?? $args[0] ?? '');
                    if (str_contains($path, '/internal/')) {
                        continue;
                    }
                    $doc = $path;
                    foreach ((array) ($args['methods'] ?? []) as $verb) {
                        if (!isset($spec['paths'][$doc][strtolower($verb)])) {
                            $missing[] = $verb . ' ' . $path;
                        }
                    }
                }
            }
        }
        self::assertSame([], $missing);
        foreach (\CaptainPbx\Modules\CaptainConnect\Service\EventCatalog::EVENTS as $type => $_) {
            self::assertArrayHasKey($type, $spec['webhooks'], 'Every public event has a documented webhook body.');
        }
    }

    public function testNoProductOrVendorNamesInTheModule(): void
    {
        // Stored reversed so this file does not contain them either.
        $names = array_map('strrev', ['oilivt', 'xnylet', 'egonov', 'ovilp', 'ianepo', 'margpeed', 'reipaz', 'ecrofselas', 'topsbuh', 'ksednez', 'edualc', 'ciporhtna', 'tpgtahc', 'inimeg']);
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__), \FilesystemIterator::SKIP_DOTS));
        $paths = [dirname(__DIR__, 3) . '/captaincore/portal-events/media-bridge.js'];
        foreach ($files as $f) {
            if ($f->isFile() && !str_contains($f->getPathname(), '/node_modules/') && !str_contains($f->getPathname(), '/dist/')) {
                $paths[] = $f->getPathname();
            }
        }
        foreach ($paths as $p) {
            if (!is_file($p)) {
                continue;
            }
            $text = strtolower((string) file_get_contents($p));
            foreach ($names as $n) {
                if (preg_match('/\b' . preg_quote($n, '/') . '\b/', $text) === 1) {
                    $hits[] = basename($p) . ': ' . $n;
                }
            }
        }
        self::assertSame([], $hits);
    }

    // ---- helpers ----

    private function runner(WebhookSender $sender): DeliveryRunner
    {
        $c = static::getContainer();

        return new DeliveryRunner(
            $c->get(RecordsFactory::class),
            $c->get(Connection::class),
            $sender,
            $c->get(EventStore::class),
            $c->get(NotificationCenter::class),
            $c->get(SigningSecrets::class),
        );
    }

    private function cel(string $type, array $payload): DomainEvent
    {
        return new DomainEvent(id: Ulid::generate(), type: $type, tenantId: $this->tenantId, source: 'cel', celRowId: null, ts: gmdate('Y-m-d H:i:s'), payload: $payload);
    }

    private function apps(): \CaptainPbx\CaptainCore\Database\Repository\Records
    {
        return static::getContainer()->get(RecordsFactory::class)->tenant('captainconnect_apps', TenantContext::forTenant($this->tenantId));
    }

    private function lab(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->switchTenant('Connect Lab', 'connect-lab');
        $this->call('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Front desk']);
        $this->call('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Sales']);
    }

    private function relogin(): void
    {
        $login = $this->login('admin', 'correct-horse-battery');
        $this->csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId]);
    }

    private function switchTenant(string $name, string $slug): void
    {
        $tenant = $this->call('POST', '/api/v1/tenants', ['name' => $name, 'slug' => $slug]);
        $this->tenantId = (string) $tenant['tenant']['id'];
        $this->slug = $slug;
        $this->call('POST', '/api/v1/tenants/select', ['tenant_id' => $this->tenantId]);
    }

    /** @return array<string, mixed> */
    private function bearer(string $method, string $url, string $token, array $body = [], array $server = []): array
    {
        $this->client->getCookieJar()->clear();
        $server += ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'];
        $this->client->request($method, $url, [], [], $server, $body === [] ? null : (string) json_encode($body));
        $b = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($b) ? $b : [];
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $url, array $body = []): array
    {
        $data = $this->api($method, $url, $body, [], $this->csrf);
        if (isset($data['csrf']) && is_string($data['csrf'])) {
            $this->csrf = $data['csrf'];
        }

        return $data;
    }
}
