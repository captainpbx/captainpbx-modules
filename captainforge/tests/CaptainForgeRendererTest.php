<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Tests;

use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;
use CaptainPbx\Modules\CaptainForge\Config\SecretMask;
use CaptainPbx\Modules\CaptainForge\Service\ConfigCheckService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaptainForgeRendererTest extends TestCase
{
    private const PJSIP = "[1001@acme]\ntype=aor\n[1001@acme]\ntype=endpoint\nallow=ulaw\n[trunk-a]\ntype=endpoint\n";

    /** @return iterable<string, array{string, string, string, int}> */
    public static function refused(): iterable
    {
        yield 'include' => ['pjsip', "[1001@acme](+type=endpoint)\n#include \"/etc/passwd\"", 'directive', 2];
        yield 'exec' => ['pjsip', '  #exec /bin/sh', 'directive', 1];
        yield 'unknown phone' => ['pjsip', "\n[9999@acme](+type=endpoint)\ntimers=no", 'missing_section', 2];
        yield 'wrong object type' => ['pjsip', "[trunk-a](+type=aor)\nqualify_frequency=30", 'missing_section', 1];
        yield 'phone without a type' => ['pjsip', "[1001@acme]\ntimers=no", 'needs_type', 1];
        yield 'no section' => ['pjsip', 'timers=no', 'no_section', 1];
        yield 'plain words' => ['pjsip', "[1001@acme](+type=endpoint)\nplease work", 'not_a_setting', 2];
        yield 'broken header' => ['pjsip', '[1001@acme', 'bad_section', 1];
        yield 'block comment' => ['pjsip', ';-- hide the rest', 'block_comment', 1];
        yield 'rtp has one section' => ['rtp', "[other]\nx=1", 'only_general', 1];
        yield 'control character' => ['logger', "[logfiles]\nx => notice\x01", 'bad_text', 2];
    }

    #[DataProvider('refused')]
    public function testTextThatCannotWorkIsNamedByLine(string $file, string $text, string $code, int $line): void
    {
        $done = (new CustomFileRenderer())->render($file, $text, $file === 'pjsip' ? self::PJSIP : '');
        self::assertSame([$code, $line], [$done->problems[0]['code'], $done->problems[0]['line']]);
        foreach (explode("\n", $done->rest . $done->general) as $written) {
            self::assertDoesNotMatchRegularExpression('/^\s*#/', $written);
        }
    }

    public function testLinesKeepTheirNumbersAndAMissingPhoneDoesNotStopTheRest(): void
    {
        $text = "[9999@acme](+type=endpoint)\ntimers=no\n\n[1001@acme](+type=endpoint)\ntimers=no";
        $lines = explode("\n", (new CustomFileRenderer())->render('pjsip', $text, self::PJSIP)->rest);
        self::assertSame(';left out: [9999@acme](+type=endpoint)', $lines[1]);
        self::assertSame(';left out: timers=no', $lines[2]);
        self::assertSame('[1001@acme](+type=endpoint)', $lines[4]);
        self::assertSame('timers=no', $lines[5]);
    }

    public function testASecondDefinitionBecomesAnAddition(): void
    {
        $r = new CustomFileRenderer();
        self::assertStringContainsString("[1001@acme](+type=endpoint)\ntype=endpoint", $r->render('pjsip', "[1001@acme]\ntype=endpoint\ntimers=no", self::PJSIP)->rest);
        self::assertStringContainsString("[global]\ntype=global", $r->render('pjsip', "[global]\ntype=global\nuser_agent=PBX", self::PJSIP)->rest);
        self::assertStringContainsString('[global](+type=global)', $r->render('pjsip', "[global]\ntype=global\nuser_agent=PBX", "[global]\ntype=global\n")->rest);
        self::assertStringContainsString('[logfiles](+)', $r->render('logger', "[logfiles]\nsupport => notice", '')->rest);
        self::assertStringContainsString('[sales](+)', $r->render('queues', "[sales]\nweight=5", "[sales]\nweight=0\n")->rest);
        $ports = $r->render('rtp', "[general]\nrtpstart = 5000", '');
        self::assertSame(['elsewhere', 2, 'rtpstart'], array_values(array_intersect_key($ports->problems[0], ['code' => 1, 'line' => 1, 'name' => 1])));
        self::assertStringNotContainsString('5000', $ports->general);
        $twice = $r->render('rtp', "[general]\ndtmftimeout=6000\nice_deny=10.0.0.0/8\nice_deny=11.0.0.0/8\n\n[general]\nDTMFtimeout=9000", '')->general;
        self::assertStringNotContainsString('6000', $twice);
        self::assertStringContainsString("ice_deny=10.0.0.0/8\nice_deny=11.0.0.0/8\n\n\nDTMFtimeout=9000", $twice);
        self::assertStringContainsString("[featuremap]\n", $r->render('features', "[featuremap](+)\nautomixmon => *7", "[featuremap]\n")->rest);
        self::assertStringContainsString("[mine]\nmember", $r->render('queues', "[mine]\nmember => PJSIP/1", '')->rest);
    }

    public function testGeneralLinesGoInFrontWhereTheFirstValueCounts(): void
    {
        $done = (new CustomFileRenderer())->render('queues', "[general]\nautofill=no\n[sales]\nweight=5", "[sales]\n");
        self::assertStringContainsString("autofill=no", $done->general);
        self::assertStringNotContainsString('[general]', $done->general . $done->rest);
        self::assertStringNotContainsString('autofill', $done->rest);
        self::assertStringContainsString('dtmftimeout=6000', (new CustomFileRenderer())->render('rtp', 'dtmftimeout=6000', '')->general);
    }

    public function testAsteriskMessagesPointAtTheTypedLine(): void
    {
        $p = ConfigCheckService::explain('pjsip', "Could not find option suitable for category '1001@acme' named 'nosuch' at line 5 of pjsip_custom.conf");
        self::assertSame(['unknown_option', 4, 'nosuch'], [$p['code'], $p['line'], $p['name']]);
        $p = ConfigCheckService::explain('pjsip', 'Error parsing timers=banana at line 3 of pjsip_custom.conf');
        self::assertSame(['bad_value', 2, 'timers=banana'], [$p['code'], $p['line'], $p['name']]);
    }

    public function testPasswordsAndPinsAreHidden(): void
    {
        $text = SecretMask::text('pjsip', "auth_type=userpass\npassword=hunter2\nusername=1001\nmd5_cred = abc");
        self::assertStringNotContainsString('hunter2', $text);
        self::assertStringNotContainsString('abc', $text);
        self::assertStringContainsString('username=1001', $text);
        self::assertStringContainsString('auth_type=userpass', $text);
        self::assertStringNotContainsString('4321', SecretMask::text('voicemail', '1001 => 4321,User,,,attach=no'));
        self::assertStringNotContainsString('s3cret', SecretMask::text('rtp', 'turnpassword=s3cret'));
    }
}
