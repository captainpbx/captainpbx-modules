<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Tests;

use CaptainPbx\CaptainCore\Asterisk\FakeAmiClient;
use CaptainPbx\Tests\Support\ApiTestCase;

final class ParkingHttpTest extends ApiTestCase
{
    public function testCreateCatalogAndDialplan(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Park Lab', 'slug' => 'park-lab'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];

        $e1 = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Alice'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e1['csrf'];

        $created = $this->api('POST', '/api/v1/parking', [
            'name' => 'Front desk',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'parking_time' => 90,
            'comeback_dial_time' => 20,
            'find_slot' => 'first',
            'is_default' => true,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $created['csrf'];
        self::assertSame('70', $created['lot']['lot_extension'] ?? null);
        self::assertTrue((bool) ($created['lot']['is_default'] ?? false));
        self::assertCount(8, $created['lot']['spaces'] ?? []);

        $this->api('POST', '/api/v1/parking', [
            'name' => 'Dup slots',
            'lot_extension' => '80',
            'slot_start' => 71,
            'slot_count' => 2,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertFalse($this->client->getResponse()->isSuccessful());
        $dupBody = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (is_array($dupBody) && isset($dupBody['csrf'])) {
            $csrf = (string) $dupBody['csrf'];
        }

        $catalog = $this->api('GET', '/api/v1/destinations/catalog');
        self::assertContains('parking', array_column($catalog['categories'] ?? [], 'type'));

        $codes = $this->api('GET', '/api/v1/featurecodes');
        self::assertResponseIsSuccessful();
        $ids = array_column($codes['codes'] ?? [], 'id');
        self::assertContains('parking.default_lot', $ids);
        self::assertContains('call.group_pickup', $ids);
        self::assertNotEmpty($codes['incall'] ?? []);

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-park-lab-parking]', $dialplan);
        self::assertStringContainsString('include => tenant-park-lab-parking', $dialplan);
        self::assertStringContainsString('Park(', $dialplan);
        self::assertStringContainsString('ParkedCall(', $dialplan);
        self::assertStringContainsString('NoOp(CaptainPBX pick up slot 71)', $dialplan);
        self::assertStringNotContainsString(',,s)', $dialplan);
        self::assertDoesNotMatchRegularExpression('/exten => 71,1,[\s\S]{0,500}PARKINGEXTEN=/', $dialplan);
        self::assertMatchesRegularExpression('/exten => 71,1,[^\n]+\n(?: same => n,[^\n]+\n)* same => n,ParkedCall\(/', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainCallStep,Kind: park', $dialplan);
        self::assertStringContainsString('UserEvent(CaptainCallStep,Kind: unpark', $dialplan);
        self::assertStringContainsString('Set(__TRANSFER_CONTEXT=tenant-park-lab-transfer)', $dialplan);
        self::assertStringContainsString('[tenant-park-lab-transfer]', $dialplan);
        self::assertStringContainsString('exten => *70,1,', $dialplan);
        self::assertStringContainsString('Goto(tenant-park-lab-parking,70,1)', $dialplan);
        self::assertStringContainsString('Set(__PARKINGLOT=park-park-lab-', $dialplan);
        self::assertStringContainsString('Set(CHANNEL(parkinglot)=park-park-lab-', $dialplan);
        self::assertStringNotContainsString('park-unconfigured', $dialplan);
        self::assertStringContainsString('[tenant-park-lab-parkinglot]', $dialplan);
        self::assertStringContainsString('Gosub(tenant-park-lab-parkinglot,s,1)', $dialplan);
        self::assertStringContainsString('exten => callee,1,', $dialplan);
        self::assertStringContainsString('Set(CHANNEL(namedcallgroup)=t-park-lab)', $dialplan);
        self::assertGreaterThanOrEqual(2, substr_count($dialplan, 'Set(__TRANSFER_CONTEXT=tenant-park-lab-transfer)'));
        self::assertStringContainsString('b(tenant-park-lab-parkinglot^callee^1)', $dialplan);
        self::assertStringContainsString('exten => 71,hint,park:', $dialplan);
        self::assertStringNotContainsString('CaptainPBX no default parking lot', $this->featuresBlock($dialplan, 'park-lab'));
        self::assertStringNotContainsString('include => tenant-park-lab-parking', $this->foreignBlock($dialplan));

        $parkingConf = (string) file_get_contents('/tmp/captain-asterisk-test/res_parking_captain.conf');
        self::assertStringContainsString('[default]', $parkingConf);
        self::assertStringContainsString('parkpos => 39990-39991', $parkingConf);
        self::assertStringContainsString('parkpos => ', $parkingConf);
        self::assertStringContainsString('comebacktoorigin => no', $parkingConf);
        self::assertStringContainsString('parkinghints => yes', $parkingConf);
        self::assertDoesNotMatchRegularExpression('/\[general\][^\[]*parkinghints/', $parkingConf);
        self::assertStringContainsString('Gosub(tenant-park-lab-park-timeout,parker,1)', $dialplan);
        self::assertStringContainsString('exten => s,1,NoOp(CaptainPBX park timeout', $dialplan);
        self::assertStringContainsString('exten => _PJSIP_.,1,Goto(s,1)', $dialplan);
        self::assertStringContainsString('Goto(l0,1)', $dialplan);
        self::assertStringContainsString('PJSIP/${CAPTAIN_PARKER_USER}\\@${CAPTAIN_PARKER_DOM}', $dialplan);
        self::assertStringContainsString('Dial(${CAPTAIN_PARKER_DIAL},20,r)', $dialplan);
        self::assertStringNotContainsString('Dial(${PARKER},', $dialplan);
        self::assertStringNotContainsString('CUT(CAPTAIN_PARKER_RAW,', $dialplan);

        $featuresConf = (string) file_get_contents('/tmp/captain-asterisk-test/features_captain.conf');
        self::assertStringContainsString('pickupexten = *8', $featuresConf);
        self::assertStringContainsString('atxfer => *2', $featuresConf);
        self::assertStringContainsString('blindxfer => ##', $featuresConf);
        self::assertStringContainsString('automixmon => *1', $featuresConf);
        self::assertStringNotContainsString('parkcall =>', $featuresConf);
        self::assertStringContainsString('disconnect => *9', $featuresConf);
        self::assertStringContainsString('featuredigittimeout = 1500', $featuresConf);
        self::assertStringContainsString('atxferdropcall = no', $featuresConf);
        self::assertStringContainsString('atxferloopdelay = 2', $featuresConf);
    }

    public function testApplySeedsDefaultLotForParkAndUnpark(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Park Seed', 'slug' => 'park-seed'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $dialplan = (string) file_get_contents('/tmp/captain-asterisk-test/extensions_captain.conf');
        self::assertStringContainsString('[tenant-park-seed-parkinglot]', $dialplan);
        self::assertStringContainsString('Gosub(tenant-park-seed-parkinglot,s,1)', $dialplan);
        self::assertStringContainsString('Goto(tenant-park-seed-parking,70,1)', $dialplan);
        self::assertStringContainsString('Park(', $dialplan);
        self::assertStringContainsString('ParkedCall(', $dialplan);
        self::assertStringContainsString('b(tenant-park-seed-parkinglot^callee^1)', $dialplan);
        self::assertStringNotContainsString('CaptainPBX no default parking lot', $dialplan);

        $lots = $this->api('GET', '/api/v1/parking');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $lots['lots'] ?? []);
        self::assertSame('70', $lots['lots'][0]['lot_extension'] ?? null);
        self::assertTrue((bool) ($lots['lots'][0]['is_default'] ?? false));
    }

    public function testGlobalSpacesUniqueAcrossTenants(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Park A', 'slug' => 'park-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $lotA = $this->api('POST', '/api/v1/parking', [
            'name' => 'A desk',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $lotA['csrf'];
        $startA = (int) ($lotA['lot']['asterisk_space_start'] ?? 0);

        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Park B', 'slug' => 'park-b'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $lotB = $this->api('POST', '/api/v1/parking', [
            'name' => 'B desk',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $startB = (int) ($lotB['lot']['asterisk_space_start'] ?? 0);
        self::assertNotSame(0, $startA);
        self::assertNotSame(0, $startB);
        self::assertNotSame($startA, $startB);
        self::assertTrue($startB >= $startA + 8 || $startA >= $startB + 8);
    }

    public function testOccupiedMapsGlobalSpaceToTenantSlotAndHidesOtherTenant(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Park Live A', 'slug' => 'park-live-a'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Pat'], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $lotA = $this->api('POST', '/api/v1/parking', [
            'name' => 'A desk',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $lotA['csrf'];
        $spaceA = (int) ($lotA['lot']['spaces'][0]['asterisk_space'] ?? 0);
        $lotNameA = (string) ($lotA['lot']['asterisk_lot'] ?? '');
        self::assertNotSame(0, $spaceA);

        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Park Live B', 'slug' => 'park-live-b'], [], $csrf);
        $csrf = (string) $b['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $lotB = $this->api('POST', '/api/v1/parking', [
            'name' => 'B desk',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $lotB['csrf'];
        $spaceB = (int) ($lotB['lot']['spaces'][0]['asterisk_space'] ?? 0);

        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->setParkedCalls([
            [
                'lot' => $lotNameA,
                'space' => $spaceA,
                'caller_number' => '1005',
                'caller_name' => 'Ada',
                'parker_number' => 'PJSIP/1001@park-live-a.example',
                'duration' => 12,
                'timeout' => 78,
            ],
            [
                'lot' => (string) ($lotB['lot']['asterisk_lot'] ?? ''),
                'space' => $spaceB,
                'caller_number' => '2002',
                'caller_name' => 'Other',
                'parker_number' => '2001',
                'duration' => 3,
                'timeout' => 87,
            ],
        ]);

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $liveA = $this->api('GET', '/api/v1/parking/occupied');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $liveA['calls'] ?? []);
        self::assertSame('71', $liveA['calls'][0]['slot'] ?? null);
        self::assertSame('1005', $liveA['calls'][0]['caller_number'] ?? null);
        self::assertSame('Ada', $liveA['calls'][0]['caller_name'] ?? null);
        self::assertSame('1001', $liveA['calls'][0]['parker_number'] ?? null);
        self::assertFalse((bool) ($liveA['calls'][0]['mine'] ?? true));
        $slot71 = null;
        foreach ($liveA['slots'] ?? [] as $row) {
            if (($row['slot'] ?? '') === '71') {
                $slot71 = $row;
                break;
            }
        }
        self::assertIsArray($slot71);
        self::assertTrue((bool) ($slot71['occupied'] ?? false));

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $liveB = $this->api('GET', '/api/v1/parking/occupied');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $liveB['calls'] ?? []);
        self::assertSame('2002', $liveB['calls'][0]['caller_number'] ?? null);
        $ami->setParkedCalls([]);
    }

    public function testPortalParkedCallsMarksMineForThisExtension(): void
    {
        $this->createPlatformAdmin();
        $admin = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($admin['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Park Portal', 'slug' => 'park-portal'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenant['tenant']['id']], [], $csrf);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '1001', 'display_name' => 'Pat'], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass = (string) ($ext['extension']['web_password'] ?? '');
        $csrf = (string) $ext['csrf'];
        $lot = $this->api('POST', '/api/v1/parking', [
            'name' => 'Default',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'destination_type' => 'hangup',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $space = (int) ($lot['lot']['spaces'][0]['asterisk_space'] ?? 0);
        $ami = static::getContainer()->get(FakeAmiClient::class);
        $ami->setParkedCalls([
            [
                'lot' => (string) ($lot['lot']['asterisk_lot'] ?? ''),
                'space' => $space,
                'caller_number' => '1005',
                'caller_name' => 'Ada',
                'parker_number' => '1001',
                'duration' => 8,
                'timeout' => 82,
            ],
            [
                'lot' => (string) ($lot['lot']['asterisk_lot'] ?? ''),
                'space' => $space + 1,
                'caller_number' => '1006',
                'caller_name' => 'Ben',
                'parker_number' => '1002',
                'duration' => 2,
                'timeout' => 88,
            ],
        ]);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $ok = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@park-portal',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();

        $live = $this->api('GET', '/api/v1/portal/parked-calls', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $live['calls'] ?? []);
        self::assertSame('71', $live['calls'][0]['slot'] ?? null);
        self::assertTrue((bool) ($live['calls'][0]['mine'] ?? false));
        self::assertSame('72', $live['calls'][1]['slot'] ?? null);
        self::assertFalse((bool) ($live['calls'][1]['mine'] ?? true));
        self::assertSame('1001', $live['my_number'] ?? null);
        self::assertSame('70', $live['lot_extension'] ?? null);
        $ami->setParkedCalls([]);
    }

    private function foreignBlock(string $dialplan): string
    {
        if (!preg_match('/\[tenant-park-lab-from-foreign\](.*?)\[/s', $dialplan, $m)) {
            return '';
        }

        return (string) $m[1];
    }

    private function featuresBlock(string $dialplan, string $slug): string
    {
        if (!preg_match('/\[tenant-' . preg_quote($slug, '/') . '-features\](.*?)\[/s', $dialplan, $m)) {
            return '';
        }

        return (string) $m[1];
    }
}
