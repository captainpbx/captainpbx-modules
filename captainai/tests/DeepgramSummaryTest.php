<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\Modules\CaptainAi\Transcription\DeepgramDriver;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use PHPUnit\Framework\TestCase;

final class DeepgramSummaryTest extends TestCase
{
    public function testSummaryShortIsKeptOnTheTranscript(): void
    {
        $driver = new DeepgramDriver('test-key');
        $summary = $driver->extractSummary([
            'results' => [
                'summary' => [
                    'result' => 'success',
                    'short' => 'The caller asks for a new line.',
                ],
            ],
        ]);
        self::assertSame('The caller asks for a new line.', $summary);
        $doc = (new TranscriptDocument())->build([
            'summary' => $summary,
            'provider' => 'deepgram',
            'kind' => 'call',
        ], []);
        self::assertSame('The caller asks for a new line.', $doc['summary']);
    }
}
