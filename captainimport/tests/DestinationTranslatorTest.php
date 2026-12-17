<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Map\DestinationTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DestinationTranslatorTest extends TestCase
{
    private DestinationTranslator $translator;

    protected function setUp(): void
    {
        $this->translator = new DestinationTranslator();
    }

    #[DataProvider('rows')]
    public function testTableRow(string $raw, string $type, string $ref, string $arg, bool $deferred, bool $blocked, string $issue): void
    {
        $out = $this->translator->translate($raw);
        self::assertSame($type, $out['type']);
        self::assertSame($ref, $out['ref']);
        self::assertSame($arg, $out['arg']);
        self::assertSame($deferred, $out['deferred']);
        self::assertSame($blocked, $out['blocked']);
        if ($issue === '') {
            self::assertSame([], $out['issues']);
        } else {
            self::assertSame($issue, $out['issues'][0]['code']);
        }
        if ($blocked) {
            $fields = $this->translator->fields($out);
            self::assertSame('', $fields['destination_type']);
            self::assertArrayNotHasKey('enabled', $fields);
        }
    }

    public function testLanguageSuggestsFinalTargetAndSaysWhatIsLost(): void
    {
        $out = $this->translator->translate('app-languages,3,1', [
            'languages' => ['3' => ['dest' => 'ivr-9,s,1', 'lang' => 'fr']],
        ]);
        self::assertTrue($out['blocked']);
        self::assertSame('passthrough_lost', $out['issues'][0]['code']);
        self::assertSame('language', $out['issues'][0]['message_params']['lost']);
        self::assertSame('ivr', $out['issues'][0]['suggestion']['destination_type']);
        self::assertSame('ivr:src-9', $out['issues'][0]['suggestion']['ref']);
        self::assertSame('', $this->translator->fields($out)['destination_type']);
    }

    public function testSetCidSuggestsFinalTargetAndSaysWhatIsLost(): void
    {
        $out = $this->translator->translate('app-setcid,4,1', [
            'setcid' => ['4' => ['dest' => 'ext-local,1001,1']],
        ]);
        self::assertTrue($out['blocked']);
        self::assertSame('caller_id', $out['issues'][0]['message_params']['lost']);
        self::assertSame('extension', $out['issues'][0]['suggestion']['destination_type']);
        self::assertSame('number:1001', $out['issues'][0]['suggestion']['ref']);
    }

    public function testQueueCallbackKeepsTheQueueAndSaysCallbackIsLost(): void
    {
        $out = $this->translator->translate('queuecallback-3,s,1', [
            'queues' => [['extension' => '700', 'descr' => 'Sales', 'callback_id' => '3']],
        ]);
        self::assertFalse($out['blocked']);
        self::assertTrue($out['deferred']);
        self::assertSame('queue', $out['type']);
        self::assertSame('queue:700', $out['ref']);
        self::assertSame('queue_callback', $out['issues'][0]['code']);
        self::assertSame('info', $out['issues'][0]['severity']);
    }

    public function testQueueCallbackNoQueueUsesHangsUpWithAWarning(): void
    {
        // The number is the callback's id, not a queue number: queue 1 must not be picked for callback 1.
        $out = $this->translator->translate('queuecallback-1,request,1', [
            'queues' => [['extension' => '1', 'callback_id' => 'none'], ['extension' => '700', 'callback_id' => 'none']],
        ]);
        self::assertFalse($out['blocked']);
        self::assertSame('hangup', $out['type']);
        self::assertSame('queue_callback_dropped', $out['issues'][0]['code']);
        self::assertSame('warning', $out['issues'][0]['severity']);
    }

    public function testMiscDestSuggestsAForwardingDesk(): void
    {
        $out = $this->translator->translate('ext-miscdests,5,1', [
            'miscdests' => ['5' => ['destdial' => '5551212']],
        ]);
        self::assertTrue($out['blocked']);
        self::assertSame('dest_unmapped', $out['issues'][0]['code']);
        self::assertSame('5551212', $out['issues'][0]['suggestion']['number']);
        self::assertStringContainsString('forwards', (string) $out['issues'][0]['suggestion']['text']);
    }

    /** @return list<array{string, string, string, string, bool, bool, string}> */
    public static function rows(): array
    {
        return [
            ['', 'hangup', '', '', false, false, 'dest_empty'],
            ['from-did-direct,1001,1', 'extension', 'number:1001', '', true, false, ''],
            ['ext-local,1001,1', 'extension', 'number:1001', '', true, false, ''],
            ['ext-local,vmb1001,1', 'voicemail', 'number:1001', 'busy', true, false, 'vm_variant'],
            ['ext-local,vmu1001,1', 'voicemail', 'number:1001', 'unavail', true, false, 'vm_variant'],
            ['ext-local,vms1001,1', 'voicemail', 'number:1001', 'nomsg', true, false, 'vm_variant'],
            ['ext-local,vmi1001,1', 'voicemail', 'number:1001', 'instructions', true, false, 'vm_variant'],
            ['ext-findmefollow,FM1001,1', 'extension', 'number:1001', '', true, false, ''],
            ['ext-group,600,1', 'ringgroup', 'ringgroup:600', '', true, false, ''],
            ['ext-queues,700,1', 'queue', 'queue:700', '', true, false, ''],
            ['ivr-3,s,1', 'ivr', 'ivr:src-3', '', true, false, ''],
            ['timeconditions,4,1', 'businesshours', 'profile:4', '', true, false, ''],
            ['app-daynight,2,1', 'businesshours', 'profile:daynight:2', '', true, false, ''],
            ['app-announcement-8,s,1', 'announcement', 'announcement:8', '', true, false, ''],
            ['ext-meetme,800,1', 'conference', 'conference:800', '', true, false, ''],
            ['app-pagegroups,900,1', 'page', 'page:900', '', true, false, ''],
            ['app-parking,s,1', 'parking', 'parking:default', '', true, false, ''],
            ['park-hints,70,1', 'parking', 'parking:default', '', true, false, ''],
            ['parkplus,1,1', 'parking', 'parking:default', '', true, false, ''],
            ['app-blackhole,hangup,1', 'hangup', '', '', false, false, ''],
            ['app-blackhole,busy,1', 'busy', '', '', false, false, ''],
            ['app-blackhole,congestion,1', 'congestion', '', '', false, false, ''],
            ['app-blackhole,zapateller,1', 'hangup', '', '', false, false, 'blackhole_nearest'],
            ['app-blackhole,musiconhold,1', 'hangup', '', '', false, false, 'blackhole_nearest'],
            ['app-blackhole,ring,1', 'hangup', '', '', false, false, 'blackhole_nearest'],
            ['app-blackhole,no-service,1', 'hangup', '', '', false, false, 'blackhole_nearest'],
            ['ext-miscdests,5,1', '', '', '', false, true, 'dest_unmapped'],
            ['app-directory,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['ext-vmblast,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['ext-dynroute,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['disa,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['callback,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['customdests,1,1', '', '', '', false, true, 'dest_unmapped'],
            ['custom-context,s,1', '', '', '', false, true, 'dest_unmapped'],
            ['from-internal,s,1', '', '', '', false, true, 'dest_unmapped'],
        ];
    }
}
