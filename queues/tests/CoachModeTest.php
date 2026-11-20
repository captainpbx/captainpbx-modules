<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Tests;

use CaptainPbx\Modules\Queues\Service\CoachMode;
use PHPUnit\Framework\TestCase;

final class CoachModeTest extends TestCase
{
    public function testListenIsSilentSpy(): void
    {
        self::assertSame(CoachMode::LISTEN, CoachMode::normalize('monitor'));
        self::assertSame('qE', CoachMode::chanSpyOptions('listen'));
    }

    public function testWhisperAndBargeFlags(): void
    {
        self::assertSame('qwE', CoachMode::chanSpyOptions('whisper'));
        self::assertSame('qBE', CoachMode::chanSpyOptions('barge'));
    }
}
