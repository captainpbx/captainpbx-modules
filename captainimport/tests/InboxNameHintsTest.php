<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Ingest\ChunkedUploadStore;
use PHPUnit\Framework\TestCase;

final class InboxNameHintsTest extends TestCase
{
    public function testUsualBackupNameGivesDateAndVersion(): void
    {
        self::assertSame(
            ['taken' => '2024-03-05T09:15:30', 'version' => '16.0.40'],
            ChunkedUploadStore::nameHints('20240305-091530-1709630130-16.0.40-123456789.tar.gz'),
        );
    }

    public function testOtherNamesGiveNothing(): void
    {
        self::assertSame(['taken' => null, 'version' => null], ChunkedUploadStore::nameHints('office.tar'));
        self::assertSame(['taken' => null, 'version' => null], ChunkedUploadStore::nameHints('20241399-250000-x.tgz'));
    }
}
