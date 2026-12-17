<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Tests;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\Voicemail\Jobs\PurgeJobHandler;
use CaptainPbx\Modules\Voicemail\Service\VoicemailIngestService;
use CaptainPbx\Modules\Voicemail\Service\VoicemailStorage;
use CaptainPbx\Tests\Support\ApiTestCase;
use CaptainPbx\CaptainCore\Events\EventManager;
use CaptainPbx\CaptainCore\Events\MemoryAmiEventBus;
use CaptainPbx\CaptainCore\Presence\MemoryPresenceBus;

final class VoicemailHttpTest extends ApiTestCase
{
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/captain-vm-test-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        putenv('CAPTAIN_DATADIR=' . $dir);
        $_ENV['CAPTAIN_DATADIR'] = $dir;
        $spool = $dir . '/spool';
        if (!is_dir($spool)) {
            mkdir($spool, 0700, true);
        }
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;
        parent::setUp();
    }

    public function testCrossTenantCannotStreamOtherVoicemail(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];

        $a = $this->api('POST', '/api/v1/tenants', ['name' => 'Acme', 'slug' => 'acme-vm'], [], $csrf);
        $csrf = (string) $a['csrf'];
        $b = $this->api('POST', '/api/v1/tenants', ['name' => 'Globex', 'slug' => 'globex-vm'], [], $csrf);
        $csrf = (string) $b['csrf'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $a['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $extA = $this->api('POST', '/api/v1/extensions', [
            'number' => '100',
            'display_name' => 'Acme 100',
            'vm_enabled' => false,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $extA['csrf'];
        $mbA = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $extA['extension']['id'],
            'pin' => '100',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $mbA['csrf'];
        $ingA = $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mbA['mailbox']['id'],
            'caller_id' => '200',
            'caller_name' => 'Bob',
            'duration_ms' => 5000,
            'audio_base64' => base64_encode('RIFF....WAV'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ingA['csrf'];
        $msgA = (string) $ingA['message']['id'];

        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $b['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $extB = $this->api('POST', '/api/v1/extensions', [
            'number' => '100',
            'display_name' => 'Globex 100',
            'vm_enabled' => false,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $extB['csrf'];
        $mbB = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $extB['extension']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $mbB['csrf'];
        $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mbB['mailbox']['id'],
            'caller_id' => '300',
            'duration_ms' => 1000,
            'audio_base64' => base64_encode('RIFF....WAV'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        // Still in tenant B - cannot fetch Acme message
        $this->api('GET', '/api/v1/voicemail/messages/' . $msgA);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->client->request('GET', '/api/v1/voicemail/messages/' . $msgA . '/audio');
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testQuotaRejectsWhenFull(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'QuotaCo', 'slug' => 'quota-vm'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '200',
            'display_name' => 'Quota 200',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $mb = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        $csrf = (string) $mb['csrf'];
        $this->api('PATCH', '/api/v1/voicemail/mailboxes/' . $mb['mailbox']['id'], [
            'max_storage_bytes' => 8,
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mb['mailbox']['id'],
            'caller_id' => '1',
            'audio_base64' => base64_encode('0123456789ABCDEF'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTemplatePreviewAndEmailSkippedWhenOff(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'MailCo', 'slug' => 'mail-vm'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $current = $this->api('GET', '/api/v1/voicemail/templates');
        self::assertResponseIsSuccessful();
        self::assertFalse((bool) ($current['email']['saved'] ?? true));
        self::assertStringContainsString('{{extension}}', (string) $current['email']['subject']);

        $preview = $this->api('POST', '/api/v1/voicemail/templates/preview', [
            'subject' => 'VM {{extension}} from {{caller_id}}',
            'body_text' => 'Hi {{user_name}} from {{caller_name}}',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('100', (string) $preview['preview']['subject']);
        self::assertStringContainsString('Pat Lee', (string) $preview['preview']['body_text']);
        $keys = array_column($preview['preview']['variables'] ?? [], 'key');
        self::assertContains('user_name', $keys);
        $csrf = (string) $preview['csrf'];

        $branded = $this->api('POST', '/api/v1/voicemail/templates/preview', [
            'subject' => '{{system_name}}',
            'body_text' => 'ok',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $branded['csrf'];
        $this->api('PUT', '/api/v1/settings', ['product_name' => 'Acme Voice'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $afterBrand = $this->api('POST', '/api/v1/voicemail/templates/preview', [
            'subject' => '{{system_name}}',
            'body_text' => 'ok',
        ], [], $csrf);
        $brandedSubject = (string) ($afterBrand['preview']['subject'] ?? '');
        $csrf = (string) $afterBrand['csrf'];
        $this->api('PUT', '/api/v1/settings', ['product_name' => 'CaptainPBX'], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        self::assertSame('Acme Voice', $brandedSubject);

        $saved = $this->api('PUT', '/api/v1/voicemail/templates', [
            'subject' => 'Voicemail for {{extension}}',
            'body_text' => 'New message from {{caller_name}}',
            'body_html' => '<p>New message from {{caller_name}}</p>',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) ($saved['email']['saved'] ?? false));
        self::assertSame('Voicemail for {{extension}}', $saved['email']['subject']);
        $csrf = (string) $saved['csrf'];

        $again = $this->api('GET', '/api/v1/voicemail/templates');
        self::assertTrue((bool) ($again['email']['saved'] ?? false));
        self::assertSame('Voicemail for {{extension}}', $again['email']['subject']);

        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '101',
            'display_name' => 'Mail 101',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $mb = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        self::assertSame('off', $mb['mailbox']['email_mode']);
        $csrf = (string) $mb['csrf'];
        $ing = $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mb['mailbox']['id'],
            'caller_id' => '9',
            'audio_base64' => base64_encode('RIFF'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('skipped', $ing['message']['email_status']);
    }

    public function testMarkHeardAndUnheard(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'HeardCo', 'slug' => 'heard-vm'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '102',
            'display_name' => 'Heard 102',
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $mb = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        $csrf = (string) $mb['csrf'];
        $ing = $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mb['mailbox']['id'],
            'caller_id' => '9',
            'audio_base64' => base64_encode('RIFF'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ing['csrf'];
        $id = (string) $ing['message']['id'];

        $before = $this->api('GET', '/api/v1/voicemail/messages/' . $id);
        self::assertResponseIsSuccessful();
        self::assertTrue((bool) $before['message']['is_new']);

        $read = $this->api('POST', '/api/v1/voicemail/messages/' . $id . '/read', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse((bool) $read['message']['is_new']);
        self::assertSame('old', $read['message']['folder']);
        $csrf = (string) $read['csrf'];

        $old = $this->api('GET', '/api/v1/voicemail/messages?folder=old');
        self::assertCount(1, $old['messages']);
        self::assertSame($id, $old['messages'][0]['id']);
        self::assertSame(0, $old['folders']['inbox'] ?? null);
        self::assertSame(1, $old['folders']['old'] ?? null);
        $inbox = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(0, $inbox['messages']);
        self::assertSame(0, $inbox['folders']['inbox'] ?? null);
        self::assertSame(1, $inbox['folders']['old'] ?? null);

        $unread = $this->api('POST', '/api/v1/voicemail/messages/' . $id . '/unread', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('message', $unread);
        self::assertIsArray($unread['message']);
        self::assertTrue((bool) ($unread['message']['is_new'] ?? false), json_encode($unread));
        self::assertSame('inbox', $unread['message']['folder']);
        self::assertTrue(($unread['message']['read_at'] ?? null) === null || $unread['message']['read_at'] === '');
        $afterUnread = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(1, $afterUnread['messages']);
        self::assertSame(1, $afterUnread['folders']['inbox'] ?? null);
        self::assertSame(0, $afterUnread['folders']['old'] ?? null);
    }

    public function testReadMovesAsteriskSpoolIntoOld(): void
    {
        $spool = sys_get_temp_dir() . '/captain-vm-old-' . getmypid();
        $inbox = $spool . '/voicemail/vm-heard-spool/103/INBOX';
        mkdir($inbox, 0700, true);
        file_put_contents($inbox . '/msg0001.txt', "callerid=\"Ann\" <555>\nduration=3\n");
        file_put_contents($inbox . '/msg0001.wav', 'RIFFWAVE');
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'HeardSpool', 'slug' => 'heard-spool'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '103',
            'display_name' => 'Heard 103',
            'vm_enabled' => true,
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('MessageWaiting', [
            'Mailbox' => '103@vm-heard-spool',
            'Waiting' => 'yes',
            'New' => '1',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(1, $list['messages']);
        $id = (string) $list['messages'][0]['id'];
        $this->api('POST', '/api/v1/voicemail/messages/' . $id . '/read', [], [], $csrf);
        self::assertResponseIsSuccessful();

        self::assertFileDoesNotExist($inbox . '/msg0001.wav');
        self::assertFileExists($spool . '/voicemail/vm-heard-spool/103/Old/msg0001.wav');
        $old = $this->api('GET', '/api/v1/voicemail/messages?folder=old');
        self::assertCount(1, $old['messages']);
        self::assertSame($id, $old['messages'][0]['id']);
    }

    public function testHearOneOfTwoDoesNotRedepositOnMwi(): void
    {
        $spool = sys_get_temp_dir() . '/captain-vm-two-' . getmypid();
        $inbox = $spool . '/voicemail/vm-hear-two/104/INBOX';
        mkdir($inbox, 0700, true);
        $t1 = time() - 20;
        $t2 = time() - 10;
        file_put_contents($inbox . '/msg0000.txt', "msg_id=vm-ann\norigtime={$t1}\ncallerid=\"Ann\" <555>\nduration=3\n");
        file_put_contents($inbox . '/msg0000.wav', 'RIFFWAVE');
        file_put_contents($inbox . '/msg0001.txt', "msg_id=vm-bob\norigtime={$t2}\ncallerid=\"Bob\" <556>\nduration=4\n");
        file_put_contents($inbox . '/msg0001.wav', 'RIFFWAV2');
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'HearTwo', 'slug' => 'hear-two'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '104',
            'display_name' => 'Hear 104',
            'vm_enabled' => true,
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('MessageWaiting', [
            'Mailbox' => '104@vm-hear-two',
            'Waiting' => 'yes',
            'New' => '2',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(2, $list['messages']);
        self::assertSame(2, $list['folders']['inbox'] ?? null);
        $ann = null;
        foreach ($list['messages'] as $row) {
            if (($row['caller_id'] ?? '') === '555') {
                $ann = $row;
            }
        }
        self::assertIsArray($ann);
        $this->api('POST', '/api/v1/voicemail/messages/' . $ann['id'] . '/read', [], [], $csrf);
        self::assertResponseIsSuccessful();

        $remain = glob($inbox . '/msg*.txt') ?: [];
        self::assertCount(1, $remain);
        $remainBase = preg_replace('/\.txt$/', '', basename($remain[0])) ?? '';
        if ($remainBase !== 'msg0000') {
            foreach (glob($inbox . '/' . $remainBase . '.*') ?: [] as $file) {
                $extn = substr($file, (int) strrpos($file, '.'));
                rename($file, $inbox . '/msg0000' . $extn);
            }
        }

        $presence = static::getContainer()->get(MemoryPresenceBus::class);
        $before = count(array_values(array_filter(
            $presence->publishedFor((string) $t['tenant']['id']),
            static fn (array $row): bool => ($row['topic'] ?? '') === 'voicemail.deposited',
        )));
        self::assertSame(2, $before);

        $bus->publish('MessageWaiting', [
            'Mailbox' => '104@vm-hear-two',
            'Waiting' => 'yes',
            'New' => '1',
            'Old' => '1',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $fanouts = array_values(array_filter(
            $presence->publishedFor((string) $t['tenant']['id']),
            static fn (array $row): bool => ($row['topic'] ?? '') === 'voicemail.deposited',
        ));
        self::assertCount(2, $fanouts);

        $inboxList = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(1, $inboxList['messages']);
        self::assertSame('556', $inboxList['messages'][0]['caller_id']);
        self::assertSame(1, $inboxList['folders']['inbox'] ?? null);
        self::assertSame(1, $inboxList['folders']['old'] ?? null);
        $old = $this->api('GET', '/api/v1/voicemail/messages?folder=old');
        self::assertCount(1, $old['messages']);
        self::assertSame('555', $old['messages'][0]['caller_id']);
        self::assertFalse((bool) $old['messages'][0]['is_new']);
    }

    public function testLeftoverHeardInboxFileDoesNotInflateNewCount(): void
    {
        $spool = sys_get_temp_dir() . '/captain-vm-leftover-' . getmypid();
        $inbox = $spool . '/voicemail/vm-leftover/105/INBOX';
        $oldDir = $spool . '/voicemail/vm-leftover/105/Old';
        mkdir($inbox, 0700, true);
        mkdir($oldDir, 0700, true);
        $tHeard = time() - 60;
        $tNew = time() - 5;
        // Heard deposit still sitting in INBOX (Asterisk move failed earlier).
        file_put_contents(
            $inbox . '/msg0000.txt',
            "msg_id=vm-heard-left\norigtime={$tHeard}\ncallerid=\"Ann\" <555>\nduration=2\n",
        );
        file_put_contents($inbox . '/msg0000.wav', 'RIFFOLD');
        file_put_contents(
            $inbox . '/msg0001.txt',
            "msg_id=vm-brand-new\norigtime={$tNew}\ncallerid=\"Bob\" <556>\nduration=7\n",
        );
        file_put_contents($inbox . '/msg0001.wav', 'RIFFNEW');
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'Leftover', 'slug' => 'leftover'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '105',
            'display_name' => 'Leftover 105',
            'vm_enabled' => true,
        ], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('MessageWaiting', [
            'Mailbox' => '105@vm-leftover',
            'Waiting' => 'yes',
            'New' => '2',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $list = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(2, $list['messages']);
        $heard = null;
        foreach ($list['messages'] as $row) {
            if (($row['caller_id'] ?? '') === '555') {
                $heard = $row;
            }
        }
        self::assertIsArray($heard);
        $this->api('POST', '/api/v1/voicemail/messages/' . $heard['id'] . '/read', [], [], $csrf);
        self::assertResponseIsSuccessful();

        // Simulate failed Asterisk move: put the heard files back in INBOX beside the new one.
        foreach (glob($oldDir . '/msg*.*') ?: [] as $file) {
            $name = basename($file);
            rename($file, $inbox . '/' . $name);
        }
        // Compact names like Asterisk often does after a listen.
        $txts = glob($inbox . '/msg*.txt') ?: [];
        self::assertCount(2, $txts);

        $bus->publish('MessageWaiting', [
            'Mailbox' => '105@vm-leftover',
            'Waiting' => 'yes',
            'New' => '2',
            'Old' => '0',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();

        $inboxList = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(1, $inboxList['messages']);
        self::assertSame(1, $inboxList['folders']['inbox'] ?? null);
        self::assertSame('556', $inboxList['messages'][0]['caller_id']);
        $old = $this->api('GET', '/api/v1/voicemail/messages?folder=old');
        self::assertCount(1, $old['messages']);
        self::assertSame('555', $old['messages'][0]['caller_id']);
    }

    public function testAmiMessageWaitingIngestsSingleMailbox(): void
    {
        $spool = sys_get_temp_dir() . '/captain-ami-spool-' . getmypid();
        $inbox = $spool . '/voicemail/vm-ami-ingest/100/INBOX';
        mkdir($inbox, 0700, true);
        // Asterisk always writes origtime and msg_id; ingest uses them to follow a message between folders.
        file_put_contents($inbox . '/msg0001.txt', "callerid=\"Ann\" <555>\nduration=3\norigtime=" . time() . "\nmsg_id=" . time() . "-00000001\n");
        file_put_contents($inbox . '/msg0001.wav', 'RIFFWAVE');
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;

        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'AmiIngest', 'slug' => 'ami-ingest'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '100',
            'display_name' => 'AMI 100',
            'vm_enabled' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ext['csrf'];
        $mb = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);

        $bus = static::getContainer()->get(MemoryAmiEventBus::class);
        $bus->publish('MessageWaiting', [
            'Mailbox' => '100@vm-ami-ingest',
            'Waiting' => 'yes',
            'New' => '1',
        ], gmdate('Y-m-d H:i:s'));
        $result = static::getContainer()->get(EventManager::class)->runOnce();
        self::assertSame(1, $result['ami_processed']);

        $list = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list['messages']);
        self::assertSame('555', $list['messages'][0]['caller_id']);

        $oldDir = $spool . '/voicemail/vm-ami-ingest/100/Old';
        mkdir($oldDir, 0700, true);
        rename($inbox . '/msg0001.txt', $oldDir . '/msg0001.txt');
        rename($inbox . '/msg0001.wav', $oldDir . '/msg0001.wav');
        $bus->publish('MessageWaiting', [
            'Mailbox' => '100@vm-ami-ingest',
            'Waiting' => 'no',
            'New' => '0',
            'Old' => '1',
        ], gmdate('Y-m-d H:i:s'));
        static::getContainer()->get(EventManager::class)->runOnce();
        $heard = $this->api('GET', '/api/v1/voicemail/messages?folder=old');
        self::assertCount(1, $heard['messages']);
        self::assertFalse((bool) $heard['messages'][0]['is_new']);
        $stillNew = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertCount(0, $stillNew['messages']);

        $presence = static::getContainer()->get(MemoryPresenceBus::class);
        $fanouts = array_values(array_filter(
            $presence->publishedFor((string) $t['tenant']['id']),
            static fn (array $row): bool => ($row['topic'] ?? '') === 'voicemail.deposited',
        ));
        self::assertNotEmpty($fanouts);
        self::assertSame((string) $ext['extension']['id'], (string) ($fanouts[0]['extension_id'] ?? ''));
    }

    public function testADeletedMessageLeavesThePhoneAndDoesNotComeBack(): void
    {
        $spool = sys_get_temp_dir() . '/captain-vm-del-' . getmypid();
        $box = $spool . '/voicemail/vm-del-spool/106';
        mkdir($box . '/INBOX', 0700, true);
        mkdir($box . '/Family', 0700, true);
        $at = time() - 60;
        $put = static function (string $dir, string $base, int $time, string $id) use ($box, $at): void {
            file_put_contents("$box/$dir/$base.txt", "callerid=\"Ann\" <555>\nduration=" . (3 + $time - $at) . "\norigtime=$time\n" . ($id === '' ? '' : "msg_id=$id\n"));
            file_put_contents("$box/$dir/$base.wav", 'RIFFWAVE');
        };
        $put('INBOX', 'msg0000', $at, $at . '-00000001');
        $put('INBOX', 'msg0001', $at + 5, $at . '-00000002');
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $_ENV['CAPTAIN_ASTERISK_SPOOL'] = $spool;

        $this->createPlatformAdmin();
        $csrf = (string) $this->login('admin', 'correct-horse-battery')['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'DelSpool', 'slug' => 'del-spool'], [], $csrf);
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], (string) $t['csrf']);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', ['number' => '106', 'display_name' => 'Del 106', 'vm_enabled' => true], [], $csrf);
        $csrf = (string) $ext['csrf'];
        $this->api('POST', '/api/v1/voicemail/mailboxes', ['extension_id' => $ext['extension']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $scan = static fn (): array => static::getContainer()->get(VoicemailIngestService::class)->scanMailbox((string) $t['tenant']['id'], '106');
        $ctx = TenantContext::forTenant((string) $t['tenant']['id']);
        $rows = static fn (): array => static::getContainer()->get(RecordsFactory::class)->tenant('vm_messages', $ctx)->all();
        self::assertSame(2, $scan()['ingested']);

        // The person filed it under Family on the phone. Deleting finds it there and leaves the other one alone.
        foreach (['txt', 'wav'] as $x) {
            rename("$box/INBOX/msg0000.$x", "$box/Family/msg0000.$x");
        }
        $first = array_values(array_filter($rows(), static fn (array $r): bool => $r['asterisk_msg'] === $at . '-00000001'))[0];
        $this->api('DELETE', '/api/v1/voicemail/messages/' . $first['id'], [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFileDoesNotExist($box . '/Family/msg0000.txt');
        self::assertFileExists($box . '/INBOX/msg0001.wav');
        self::assertSame(0, $scan()['ingested']);

        // The phone system was away during the delete: the copy goes at the next check, not into the inbox.
        $put('INBOX', 'msg0000', $at, $at . '-00000001');
        self::assertSame(0, $scan()['ingested']);
        self::assertFileDoesNotExist($box . '/INBOX/msg0000.txt');

        // A new message that gets the freed file name is a new message.
        $put('INBOX', 'msg0000', $at + 30, $at . '-00000003');
        self::assertSame(1, $scan()['ingested']);

        // While the phone still has a copy, the purge keeps the row; afterwards it goes.
        $put('Family', 'msg0000', $at, $at . '-00000001');
        static::getContainer()->get(RecordsFactory::class)->tenant('vm_messages', $ctx)->update((string) $first['id'], ['deleted_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        $purge = static::getContainer()->get(PurgeJobHandler::class);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            chmod($box . '/Family', 0500);
            self::assertSame('purged=0', $purge->handle('r', 'platform'));
            chmod($box . '/Family', 0700);
        }
        self::assertSame('purged=1', $purge->handle('r', 'platform'));
        self::assertFileDoesNotExist($box . '/Family/msg0000.txt');
        self::assertCount(2, $rows());
    }

    public function testAFileNameAloneNeverDeletesANewerMessage(): void
    {
        $spool = sys_get_temp_dir() . '/captain-vm-name-' . getmypid();
        mkdir($spool . '/voicemail/vm-x/1/INBOX', 0700, true);
        file_put_contents($spool . '/voicemail/vm-x/1/INBOX/msg0000.txt', "origtime=1000\nmsg_id=1000-1\n");
        putenv('CAPTAIN_ASTERISK_SPOOL=' . $spool);
        $storage = static::getContainer()->get(VoicemailStorage::class);
        self::assertNull($storage->findAsteriskMessage('x', '1', 'msg0000', 900));
        self::assertSame(['folder' => 'INBOX', 'base' => 'msg0000', 'msg_id' => '1000-1'], $storage->findAsteriskMessage('x', '1', 'msg0000', 1000));
        self::assertNull($storage->findAsteriskMessage('x', '1', '', 1000));
    }

    public function testApplyWritesVoicemailCaptainFromMailboxSettings(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'VmGen', 'slug' => 'vmgen'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/extensions', [
            'number' => '2001',
            'display_name' => 'Pat',
            'vm_enabled' => true,
            'vm_pin' => '4321',
        ], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/asterisk/apply', [], [], $csrf);
        self::assertResponseIsSuccessful();

        $dir = static::getContainer()->get(ConfigurationManager::class)->outputDirectory();
        $vm = (string) file_get_contents($dir . '/voicemail_captain.conf');
        self::assertStringContainsString('[vm-vmgen]', $vm);
        self::assertStringContainsString('2001 => 4321,Pat,', $vm);
        self::assertStringContainsString('pollmailboxes=yes', $vm);
        self::assertStringContainsString('moveheard=yes', $vm);
        $pjsip = (string) file_get_contents($dir . '/pjsip_captain.conf');
        self::assertStringContainsString('mailboxes=2001@vm-vmgen', $pjsip);
        $dp = (string) file_get_contents($dir . '/extensions_captain.conf');
        self::assertStringContainsString('Goto(tenant-vmgen-vm,2001,1)', $dp);
        self::assertStringContainsString('VoiceMail(2001@vm-vmgen', $dp);
    }

    public function testVoicemailIsADestinationOnlyInItsOwnOrganization(): void
    {
        $this->createPlatformAdmin();
        $csrf = (string) $this->login('admin', 'correct-horse-battery')['csrf'];
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'VmOther', 'slug' => 'vm-other'], [], $csrf);
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'VmDest', 'slug' => 'vm-dest'], [], (string) $other['csrf']);
        $sel = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], (string) $t['csrf']);
        $this->api('POST', '/api/v1/extensions', ['number' => '2001', 'display_name' => 'Pat', 'vm_enabled' => true, 'vm_pin' => '4321'], [], (string) $sel['csrf']);
        $targets = [];
        foreach ($this->api('GET', '/api/v1/destinations/catalog')['categories'] as $c) {
            if ($c['type'] === 'voicemail') {
                $targets = $c['targets'];
            }
        }
        self::assertCount(1, $targets);
        self::assertSame('2001 — Pat', $targets[0]['label']);
        $registry = static::getContainer()->get(\CaptainPbx\CaptainCore\Destination\DestinationRegistry::class);
        $ref = new \CaptainPbx\CaptainCore\Destination\DestinationRef('voicemail', (string) $targets[0]['id']);
        $mine = \CaptainPbx\CaptainCore\Database\Tenant\TenantContext::forTenant((string) $t['tenant']['id']);
        self::assertSame(['Set(VM_DIALSTATUS=)', 'Goto(tenant-vm-dest-vm,2001,1)'], $registry->compile($mine, $ref));
        self::assertFalse($registry->exists(\CaptainPbx\CaptainCore\Database\Tenant\TenantContext::forTenant((string) $other['tenant']['id']), $ref));
        $factory = static::getContainer()->get(\CaptainPbx\CaptainCore\Database\Repository\RecordsFactory::class);
        $factory->tenant('vm_mailboxes', $mine)->update((string) $targets[0]['id'], ['enabled' => 0]);
        self::assertFalse($registry->exists($mine, $ref), 'A mailbox that is off is not a destination.');
    }

    public function testPortalTenantAdminSeesOnlyOwnMailbox(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'VmOwn', 'slug' => 'vm-own'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $e1 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Harsha',
            'vm_enabled' => true,
            'role' => 'tenant_admin',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass1 = (string) $e1['extension']['web_password'];
        $csrf = (string) $e1['csrf'];
        $e3 = $this->api('POST', '/api/v1/extensions', [
            'number' => '1003',
            'display_name' => 'Deepti',
            'vm_enabled' => true,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $e3['csrf'];
        $mb3 = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $e3['extension']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $mb3['csrf'];
        $ing = $this->api('POST', '/api/v1/voicemail/messages/ingest', [
            'mailbox_id' => $mb3['mailbox']['id'],
            'caller_id' => '1004',
            'caller_name' => 'Sara',
            'duration_ms' => 4000,
            'audio_base64' => base64_encode('RIFF....WAV'),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $ing['csrf'];

        $adminList = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $adminList['messages']);
        self::assertSame(1, $adminList['total'] ?? null);
        self::assertSame(1, $adminList['page'] ?? null);
        self::assertArrayHasKey('inbox', $adminList['folders'] ?? []);
        self::assertSame('1003', $adminList['messages'][0]['extension_number'] ?? null);
        self::assertSame('1004', $adminList['messages'][0]['caller_id'] ?? null);

        $report = $this->api('GET', '/api/v1/voicemail/report');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $report['items'] ?? []);
        self::assertSame('1003', $report['items'][0]['extension_number'] ?? null);
        self::assertSame('Sara', $report['items'][0]['caller_name'] ?? null);
        $sum = $this->api('GET', '/api/v1/voicemail/summary');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $sum['window']['messages'] ?? null);
        self::assertSame(1, $sum['window']['new'] ?? null);
        $found = $this->api('GET', '/api/v1/voicemail/report?q=Sara');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $found['items'] ?? []);
        $miss = $this->api('GET', '/api/v1/voicemail/report?q=nobody-xyz');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $miss['items'] ?? []);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $ok = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@vm-own',
            'password' => $pass1,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        self::assertContains('voicemail.admin', $ok['user']['permissions'] ?? []);

        $portal = $this->api('GET', '/api/v1/voicemail/messages?folder=inbox', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $portal['messages'] ?? []);
        self::assertSame(0, $portal['total'] ?? null);
        $this->api('GET', '/api/v1/voicemail/report', [], [], null, 'portal');
        self::assertResponseStatusCodeSame(403);
        $this->api('GET', '/api/v1/voicemail/summary', [], [], null, 'portal');
        self::assertResponseStatusCodeSame(403);
        $home = $this->api('GET', '/api/v1/portal/home', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $home['unread_voicemail'] ?? null);
    }

    public function testMailboxGreetingsPhoneUploadAndPortalOwn(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) $login['csrf'];
        $t = $this->api('POST', '/api/v1/tenants', ['name' => 'GreetCo', 'slug' => 'greet-vm'], [], $csrf);
        $csrf = (string) $t['csrf'];
        $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $t['tenant']['id']], [], $csrf);
        $csrf = json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $ext = $this->api('POST', '/api/v1/extensions', [
            'number' => '1001',
            'display_name' => 'Pat',
            'vm_enabled' => true,
            'role' => 'tenant_user',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $pass = (string) $ext['extension']['web_password'];
        $csrf = (string) $ext['csrf'];
        $mb = $this->api('POST', '/api/v1/voicemail/mailboxes', [
            'extension_id' => $ext['extension']['id'],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $mb['csrf'];
        $mailboxId = (string) $mb['mailbox']['id'];

        $empty = $this->api('GET', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings');
        self::assertResponseIsSuccessful();
        self::assertCount(4, $empty['greetings'] ?? []);
        self::assertSame('*97', $empty['record_hint']['code'] ?? null);
        self::assertFalse((bool) ($empty['greetings'][0]['recorded'] ?? true));

        $spoolDir = (string) getenv('CAPTAIN_ASTERISK_SPOOL') . '/voicemail/vm-greet-vm/1001';
        mkdir($spoolDir, 0700, true);
        file_put_contents($spoolDir . '/unavail.wav', $this->tinyWav());

        $listed = $this->api('GET', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings');
        self::assertResponseIsSuccessful();
        $unavail = $this->greetingBySlot($listed['greetings'] ?? [], 'unavailable');
        self::assertTrue((bool) ($unavail['recorded'] ?? false));
        self::assertSame('phone', $unavail['source'] ?? null);

        $this->client->request('GET', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings/unavailable/audio');
        self::assertResponseIsSuccessful();

        $wav = sys_get_temp_dir() . '/captain-vm-greet-' . bin2hex(random_bytes(4)) . '.wav';
        file_put_contents($wav, $this->tinyWav());
        $this->client->request(
            'POST',
            '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings/busy',
            ['csrf_token' => $csrf],
            ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($wav, 'busy.wav', 'audio/wav', null, true)],
            ['HTTP_X_CSRF_TOKEN' => $csrf],
        );
        self::assertResponseIsSuccessful();
        $uploaded = json_decode((string) $this->client->getResponse()->getContent(), true);
        $busy = $this->greetingBySlot($uploaded['greetings'] ?? [], 'busy');
        self::assertTrue((bool) ($busy['recorded'] ?? false));
        self::assertSame('upload', $busy['source'] ?? null);
        self::assertFileExists($spoolDir . '/busy.wav');
        $csrf = (string) ($uploaded['csrf'] ?? $csrf);

        $cleared = $this->api('DELETE', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings/busy', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $busyGone = $this->greetingBySlot($cleared['greetings'] ?? [], 'busy');
        self::assertFalse((bool) ($busyGone['recorded'] ?? true));
        self::assertFileDoesNotExist($spoolDir . '/busy.wav');
        $csrf = (string) ($cleared['csrf'] ?? $csrf);

        $this->api('GET', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings/nope/audio');
        self::assertResponseStatusCodeSame(404);

        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);
        $ok = $this->api('POST', '/api/v1/portal/login', [
            'login' => '1001@greet-vm',
            'password' => $pass,
        ], [], $this->csrfToken('portal'), 'portal');
        self::assertResponseIsSuccessful();
        $own = $this->api('GET', '/api/v1/voicemail/mailbox/greetings', [], [], null, 'portal');
        self::assertResponseIsSuccessful();
        $ownUnavail = $this->greetingBySlot($own['greetings'] ?? [], 'unavailable');
        self::assertTrue((bool) ($ownUnavail['recorded'] ?? false));
        $this->api('GET', '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings', [], [], null, 'portal');
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function greetingBySlot(array $rows, string $slot): array
    {
        foreach ($rows as $row) {
            if (($row['slot'] ?? '') === $slot) {
                return $row;
            }
        }

        return [];
    }

    private function tinyWav(): string
    {
        $data = str_repeat("\x00\x00", 800);

        return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('V', 16)
            . pack('v', 1) . pack('v', 1) . pack('V', 8000) . pack('V', 16000)
            . pack('v', 2) . pack('v', 16) . 'data' . pack('V', strlen($data)) . $data;
    }
}
