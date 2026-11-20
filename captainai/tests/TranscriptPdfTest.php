<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptPdf;
use PHPUnit\Framework\TestCase;

final class TranscriptPdfTest extends TestCase
{
    public function testPdfNamesCallerAndCallee(): void
    {
        $pdf = (new TranscriptPdf())->render([
            'conversation' => [
                'kind' => 'call',
                'created_at' => '2026-11-05T12:16:02Z',
                'usage_seconds' => 36,
                'sentiment_overall' => 'negative',
                'party_a' => ['name' => 'User 1002', 'number' => '1002'],
                'party_b' => ['name' => 'User 1001', 'number' => '1001'],
            ],
            'summary' => 'Jake asks for a new line and Ben schedules it.',
            'utterances' => [
                ['start' => 1.2, 'role' => 'callee', 'label' => 'User 1001', 'text' => 'How can I help?'],
                ['start' => 4.0, 'role' => 'caller', 'label' => 'User 1002', 'text' => 'I need a line.'],
            ],
        ]);

        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertStringContainsString('%%EOF', $pdf);
        self::assertStringContainsString('Summary', $pdf);
        self::assertStringContainsString('Caller', $pdf);
        self::assertStringContainsString('Callee', $pdf);
        self::assertStringContainsString('User 1002', $pdf);
        self::assertStringContainsString('User 1001', $pdf);
        self::assertStringContainsString('I need a line.', $pdf);
        self::assertStringContainsString('negative', $pdf);
        self::assertStringContainsString('Jake asks for a new line and Ben schedules it.', $pdf);
    }
}
