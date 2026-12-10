<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\Modules\CaptainImport\Ingest\SshPullPlan;
use PHPUnit\Framework\TestCase;

final class SshPullPlanTest extends TestCase
{
    public function testFullAndDeltaAllowlists(): void
    {
        $full = SshPullPlan::request('full');
        self::assertSame('', $full['newer_than']);
        self::assertSame(['asterisk', 'asteriskcdrdb'], $full['databases']);
        self::assertContains('/etc/asterisk/voicemail.conf', $full['paths']);
        self::assertNotContains('/etc/asterisk', $full['paths']);
        SshPullPlan::assertAllowlisted($full['paths'], 'full');

        $delta = SshPullPlan::request('delta', '2024-01-01 00:00:00');
        self::assertSame(['/var/spool/asterisk/voicemail', '/var/spool/asterisk/monitor'], $delta['paths']);
        self::assertSame(['asteriskcdrdb'], $delta['databases']);
        self::assertSame('2024-01-01 00:00:00', $delta['newer_than']);
    }

    public function testDeniedPathAndMissingMarker(): void
    {
        try {
            SshPullPlan::assertAllowlisted(['/etc/passwd'], 'full');
            self::fail('A path outside the allowlist must be rejected.');
        } catch (ValidationException $e) {
            self::assertSame(['denied'], $e->errors()['paths'] ?? null);
        }

        try {
            SshPullPlan::request('delta', '');
            self::fail('A delta without a previous pull must be rejected.');
        } catch (ValidationException $e) {
            self::assertSame(['no_pull'], $e->errors()['sync'] ?? null);
        }
    }
}
