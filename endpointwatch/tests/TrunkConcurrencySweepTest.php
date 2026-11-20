<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Tests;

use CaptainPbx\Modules\EndpointWatch\Service\TrunkConcurrencySweep;
use PHPUnit\Framework\TestCase;

final class TrunkConcurrencySweepTest extends TestCase
{
    public function testOverlappingCallsPeakAtTwo(): void
    {
        $out = (new TrunkConcurrencySweep())->walk([
            ['start_ts' => 100, 'end_ts' => 200, 'trunk_id' => 'a'],
            ['start_ts' => 150, 'end_ts' => 250, 'trunk_id' => 'a'],
        ]);

        self::assertSame(2, $out['overall_peak']);
        self::assertSame(2, $out['per_trunk']['a']);
        self::assertSame(150, $out['overall_peak_at']);
    }

    public function testHangupThenStartDoesNotOverlap(): void
    {
        $out = (new TrunkConcurrencySweep())->walk([
            ['start_ts' => 100, 'end_ts' => 200, 'trunk_id' => 'a'],
            ['start_ts' => 202, 'end_ts' => 300, 'trunk_id' => 'a'],
        ]);

        self::assertSame(1, $out['overall_peak']);
        self::assertSame(1, $out['per_trunk']['a']);
    }

    public function testOtherTrunkDoesNotRaiseThisTrunkPeak(): void
    {
        $out = (new TrunkConcurrencySweep())->walk([
            ['start_ts' => 100, 'end_ts' => 200, 'trunk_id' => 'a'],
            ['start_ts' => 100, 'end_ts' => 200, 'trunk_id' => 'b'],
        ]);

        self::assertSame(2, $out['overall_peak']);
        self::assertSame(1, $out['per_trunk']['a']);
        self::assertSame(1, $out['per_trunk']['b']);
    }
}
