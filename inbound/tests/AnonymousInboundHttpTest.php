<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\Tests\Support\ApiTestCase;

final class AnonymousInboundHttpTest extends ApiTestCase
{
    public function testUnidentifiedSipOffByDefaultAndCompilesWhenEnabled(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $created = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Acme',
            'slug' => 'acme',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['tenant']['id'];
        $csrf = (string) ($created['csrf'] ?? $csrf);
        self::assertFalse($created['tenant']['accept_unidentified_sip']);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $anonOff = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_anonymous_captain.conf');
        self::assertStringNotContainsString('[anonymous]', $anonOff);
        self::assertStringNotContainsString('type=endpoint', $anonOff);

        $patched = $this->api('PATCH', '/api/v1/tenants/' . $id, [
            'accept_unidentified_sip' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($patched['tenant']['accept_unidentified_sip']);
        $csrf = (string) ($patched['csrf'] ?? $csrf);

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $destroyedBefore = count($ami->destroyedPjsip);
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $anonOn = (string) file_get_contents('/tmp/captain-asterisk-test/pjsip_anonymous_captain.conf');
        self::assertStringContainsString("[anonymous]\ntype=endpoint\ncontext=captain-anonymous\n", $anonOn);
        self::assertStringContainsString("[anonymous@acme.sip.example.com]\ntype=endpoint\ncontext=tenant-acme-from-pstn\n", $anonOn);
        self::assertStringNotContainsString('type=aor', $anonOn);
        $dp = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[captain-anonymous]', $dp);
        self::assertStringContainsString('Goto(tenant-acme-from-pstn,${DID},1)', $dp);
        self::assertGreaterThan($destroyedBefore, count($ami->destroyedPjsip));
    }
}
