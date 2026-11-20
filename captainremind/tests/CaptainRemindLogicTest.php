<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Tests;

use CaptainPbx\Modules\CaptainRemind\Engine\CallingGuard;
use CaptainPbx\Modules\CaptainRemind\Service\ReminderRunner;
use CaptainPbx\Modules\CaptainRemind\Service\SystemSounds;
use CaptainPbx\Modules\CaptainRemind\Service\TemplateCatalog;
use CaptainPbx\Modules\CaptainRemind\Service\TouchPlanner;
use CaptainPbx\Modules\CaptainRemind\Service\TypeNormalizer;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CaptainRemindLogicTest extends TestCase
{
    private function utc(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('UTC'));
    }

    public function testScheduleUsesLocalTimeOfDayAndSkipsPastSteps(): void
    {
        // Appointment Wed 2026-12-02 09:30 in London (UTC+0 in December).
        $due = $this->utc('2026-12-02 09:30:00');
        $schedule = [['offset_minutes' => -2880, 'at' => '10:00'], ['offset_minutes' => -180, 'at' => null]];
        $times = TouchPlanner::times($schedule, $due, 'Europe/London', $this->utc('2026-11-28 12:00:00'));
        self::assertSame(['2026-11-30 10:00', '2026-12-02 06:30'], array_map(static fn (array $t): string => $t['at']->format('Y-m-d H:i'), $times));

        // Created after the first call should have happened: only the 3-hour call remains.
        $times = TouchPlanner::times($schedule, $due, 'Europe/London', $this->utc('2026-12-01 12:00:00'));
        self::assertCount(1, $times);
        self::assertSame(1, $times[0]['step']);
    }

    public function testLateReminderStillGetsOneCall(): void
    {
        $due = $this->utc('2026-12-02 09:30:00');
        $times = TouchPlanner::times([['offset_minutes' => -2880, 'at' => '10:00']], $due, 'UTC', $this->utc('2026-12-02 08:00:00'));
        self::assertCount(1, $times);
        self::assertSame('2026-12-02 08:00', $times[0]['at']->format('Y-m-d H:i'));
    }

    public function testCallingWindowIsClampedAndFollowsTheRecipientsTimeZone(): void
    {
        $window = ['timezone' => 'America/New_York', 'days' => [1, 2, 3, 4, 5], 'start' => '07:00', 'end' => '23:00'];
        // Friday 2026-12-04 23:30 UTC = 18:30 New York: inside 08:00-21:00.
        $now = $this->utc('2026-12-04 23:30:00');
        self::assertEquals($now, CallingGuard::nextOpening($window, $now));
        // Saturday 2026-12-05 03:00 UTC = Fri 22:00 New York: closed, next is Monday 08:00 local (13:00 UTC).
        $next = CallingGuard::nextOpening($window, $this->utc('2026-12-05 03:00:00'));
        self::assertSame('2026-12-07 13:00', $next?->format('Y-m-d H:i'));
        self::assertNull(CallingGuard::nextOpening(['timezone' => 'UTC', 'days' => [], 'start' => '09:00', 'end' => '17:00'], $now));
    }

    public function testNumberRules(): void
    {
        self::assertSame('+442079460000', CallingGuard::normalizeNumber(' +44 (20) 7946-0000 '));
        self::assertTrue(CallingGuard::validNumber('1001', 'extension'));
        self::assertFalse(CallingGuard::validNumber('1', 'pstn'));
        self::assertFalse(CallingGuard::validNumber('12ab', 'pstn'));
    }

    public function testRecurrence(): void
    {
        $now = $this->utc('2026-12-04 10:00:00');
        $next = ReminderRunner::nextOccurrence('2026-12-04 09:00:00', 'UTC', ['freq' => 'daily', 'interval' => 1], $now);
        self::assertSame('2026-12-05 09:00', $next?->format('Y-m-d H:i'));
        // Friday → next weekday is Monday.
        $next = ReminderRunner::nextOccurrence('2026-12-04 09:00:00', 'UTC', ['freq' => 'weekdays'], $now);
        self::assertSame('2026-12-07 09:00', $next?->format('Y-m-d H:i'));
        self::assertNull(ReminderRunner::nextOccurrence('2026-12-04 09:00:00', 'UTC', ['freq' => 'daily', 'until' => '2026-12-04'], $now));
    }

    public function testEveryShippedTemplateIsValid(): void
    {
        $catalog = new TemplateCatalog();
        $normalizer = new TypeNormalizer();
        $templates = $catalog->all();
        self::assertGreaterThanOrEqual(25, count($templates));
        foreach ($templates as $t) {
            $fields = $normalizer->normalize($t + ['name' => $t['name']]);
            self::assertNotSame('', $fields['name'], $t['key']);
            self::assertContains($t['industry'], TemplateCatalog::INDUSTRIES, $t['key']);
            self::assertNotEmpty(json_decode($fields['keys_map'], true), $t['key']);
        }
    }

    /**
     * The calling engine must stay movable into its own module: nothing under engine/ may use
     * the module's services, config providers, controllers or jobs.
     */
    public function testEngineDoesNotDependOnReminderCode(): void
    {
        $dir = dirname(__DIR__) . '/backend/engine';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        $checked = 0;
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/Modules\\\\Remind\\\\(Service|Config|Http|Jobs|Console|DataPack)\\\\/', $src, $file->getPathname());
            $checked++;
        }
        self::assertGreaterThan(5, $checked);
    }

    public function testSystemSoundsSayDatesTimesAndNumbers(): void
    {
        $d = new DateTimeImmutable('2026-12-02 10:30', new DateTimeZone('Europe/London'));
        self::assertSame(['digits/day-3', 'digits/mon-11', 'digits/h-2'], SystemSounds::date($d));
        self::assertSame(['digits/10', 'digits/30', 'digits/a-m'], SystemSounds::time($d));
        self::assertSame(['digits/4', 'digits/oclock', 'digits/p-m'], SystemSounds::time($d->setTime(16, 0)));
        self::assertSame(['digits/9', 'digits/oh', 'digits/5', 'digits/a-m'], SystemSounds::time($d->setTime(9, 5)));
        self::assertSame(['digits/20', 'digits/h-1'], array_slice(SystemSounds::date($d->setDate(2026, 12, 21)), 2));
        self::assertSame(['digits/1', 'digits/hundred', 'digits/20'], SystemSounds::number('120'));
        self::assertSame(['digits/2', 'digits/thousand', 'digits/40', 'digits/5'], SystemSounds::number(2045));
        self::assertSame(['digits/4', 'digits/8', 'digits/2', 'digits/1'], SystemSounds::digits('48-21'));
    }
}
