<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Cdr\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Cdr\Importing\CdrRecordImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class CdrRecordImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(CdrRecordImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return $this->row('1700000000.1', 0, '4101', '4102', 'internal');
    }

    protected function otherTenantRecord(): array
    {
        return $this->row('1700000000.8', 0, '4108', '4109', 'internal');
    }

    public function testSecondLegAndDailyReport(): void
    {
        $target = $this->target();
        $refs = new ImportRefs();
        $target->upsert($this->ctxA, $this->sampleRecord(), ImportMode::CreateOnly, $refs);
        $second = $this->row('1700000000.9', 1, '4101', '4103', 'internal');
        $second['linkedid'] = '1700000000.1';
        $target->upsert($this->ctxA, $second, ImportMode::CreateOnly, $refs);
        $target->upsert($this->ctxA, $this->row('1700000000.2', 0, '4101', '9000', 'outbound'), ImportMode::CreateOnly, $refs);
        $target->finish($this->ctxA);
        $rows = static::getContainer()->get(RecordsFactory::class)->tenant('cdr_records', $this->ctxA)->all();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertStringNotContainsString('#', (string) $row['linkedid']);
        }
        $days = static::getContainer()->get(RecordsFactory::class)->tenant('cdr_report_daily', $this->ctxA)->all();
        self::assertCount(1, $days);
        self::assertSame(2, (int) $days[0]['calls']);
        $target->remove($this->ctxA, (string) $rows[0]['id']);
        $left = static::getContainer()->get(RecordsFactory::class)->tenant('cdr_records', $this->ctxA)->all();
        self::assertCount(1, $left);
        $target->finish($this->ctxA);
        $days = static::getContainer()->get(RecordsFactory::class)->tenant('cdr_report_daily', $this->ctxA)->all();
        self::assertCount(1, $days);
        self::assertSame(1, (int) $days[0]['calls']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $uniqueid, int $sequence, string $src, string $dst, string $direction): array
    {
        return [
            'uniqueid' => $uniqueid,
            'linkedid' => $uniqueid,
            'sequence' => $sequence,
            'source' => $src,
            'destination' => $dst,
            'original_destination' => $dst,
            'start_at' => '2024-01-15 15:00:00',
            'answer_at' => '2024-01-15 15:00:10',
            'end_at' => '2024-01-15 15:00:30',
            'duration' => 30,
            'billsec' => 20,
            'disposition' => 'ANSWERED',
            'direction' => $direction,
            'did' => '',
            'trunk_ref' => '',
            'trunk_name' => '',
            'orig_channel' => '',
        ];
    }
}
