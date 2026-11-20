<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\Tests\Support\ApiTestCase;

final class RegistrationTest extends ApiTestCase
{
    public function testRegistrationDashboardReadsAmiOverlay(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Demo', 'slug' => 'reg'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        static::getContainer()->get(FakeAmiClient::class)->setRegistered('1001@reg.sip.example.com', true);
        $rows = $this->api('GET', '/api/v1/extensions/registrations');
        self::assertTrue($rows['extensions'][0]['registered']);
    }
}
