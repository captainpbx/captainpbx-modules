<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Tests;

use CaptainPbx\Tests\Support\ApiTestCase;

final class PagingHttpTest extends ApiTestCase
{
    public function testCreateCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Page Lab', 'slug' => 'page-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e1['csrf'];
        $e2 = $this->api('POST', '/api/v1/extensions', ['number' => '1002', 'display_name' => 'Bob'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e2['csrf'];

        $created = $this->api('POST', '/api/v1/paging', [
            'name' => 'Warehouse',
            'extension' => '9000',
            'duplex' => false,
            'busy_mode' => 'skip',
            'allow_transfer_in' => false,
            'member_ids' => [
                (string) $e1['extension']['id'],
                (string) $e2['extension']['id'],
            ],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        self::assertSame('9000', $created['group']['extension'] ?? null);
        self::assertFalse((bool) ($created['group']['allow_transfer_in'] ?? true));
        self::assertCount(2, $created['group']['members'] ?? []);

        $this->api('POST', '/api/v1/paging', [
            'name' => 'Dup',
            'extension' => '1001',
            'member_ids' => [(string) $e1['extension']['id']],
        ], [], $csrf);
        self::assertFalse($this->client->getResponse()->isSuccessful());

        $list = $this->api('GET', '/api/v1/paging');
        $busyHelp = array_column($list['busy_modes'] ?? [], 'help', 'id');
        self::assertNotSame('', trim((string) ($busyHelp['skip'] ?? '')));
        self::assertNotSame('', trim((string) ($busyHelp['force'] ?? '')));
        $alertHelp = array_column($list['alert_tokens'] ?? [], 'help', 'id');
        self::assertNotSame('', trim((string) ($alertHelp['info=alert-autoanswer'] ?? '')));
        self::assertNotSame('', trim((string) ($alertHelp['Ring Answer'] ?? '')));

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('page', array_column($catalog['categories'] ?? [], 'type'));

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-page-lab-page]', $dialplan);
        self::assertStringContainsString('include => tenant-page-lab-page', $dialplan);
        self::assertStringContainsString('Page(', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainCallStep,Kind: page', $dialplan);
        self::assertStringContainsString('BLINDTRANSFER', $dialplan);
        self::assertStringContainsString('exten => _*80.,1,', $dialplan);
        self::assertStringContainsString('[tenant-page-lab-page-aa]', $dialplan);
        self::assertStringContainsString('[tenant-page-lab-page-out]', $dialplan);
        self::assertStringContainsString('b(tenant-page-lab-page-aa^s^1)', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Alert-Info)=<http://127.0.0.1>', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Alert-Info)=Ring Answer', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Alert-Info)=Intercom', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Alert-Info)=ring-answer', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Call-Info)=<sip:127.0.0.1>', $dialplan);
        self::assertStringContainsString('PJSIP_HEADER(add,Answer-Mode)=Auto', $dialplan);
        self::assertMatchesRegularExpression('/Dial\\(PJSIP\\/[^,]+,8,b\\(tenant-page-lab-page-aa\\^s\\^1\\)\\)/', $dialplan);
        self::assertStringContainsString('Local/', $dialplan);
        self::assertStringContainsString('DEVICE_STATE(PJSIP/', $dialplan);
        self::assertStringNotContainsString('Set(PJSIP_HEADER(add,Call-Info)=answer-after=0)', $dialplan);
        self::assertStringNotContainsString('include => tenant-page-lab-page', $this->foreignBlock($dialplan));
    }

    private function foreignBlock(string $dialplan): string
    {
        if (!preg_match('/\[tenant-page-lab-from-foreign\](.*?)\[/s', $dialplan, $m)) {
            return '';
        }

        return (string) $m[1];
    }
}
