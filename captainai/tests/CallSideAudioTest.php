<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\Modules\CaptainAi\Transcription\CallSideAudio;
use CaptainPbx\Modules\CaptainAi\Transcription\DeepgramDriver;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use PHPUnit\Framework\TestCase;

final class CallSideAudioTest extends TestCase
{
    public function testStereoPutsCallerOnTheLeft(): void
    {
        $dir = sys_get_temp_dir() . '/captain-side-' . getmypid();
        @mkdir($dir, 0777, true);
        $mixed = $dir . '/call.wav';
        $this->wav($dir . '/call-in.wav', 8000, [1, 3]);
        $this->wav($dir . '/call-out.wav', 8000, [2, 4]);
        file_put_contents($mixed, 'x');

        $stereo = CallSideAudio::stereoBeside($mixed);
        self::assertNotNull($stereo);
        $raw = (string) file_get_contents($stereo);
        self::assertSame('RIFF', substr($raw, 0, 4));
        self::assertSame(2, unpack('v', substr($raw, 22, 2))[1]);
        self::assertSame(8000, unpack('V', substr($raw, 24, 4))[1]);
        $data = substr($raw, 44);
        self::assertSame([1, 2, 3, 4], array_values(unpack('v*', $data)));
        @unlink($stereo);
    }

    public function testChannelZeroStaysTheCallerEvenWhenTheySpeakSecond(): void
    {
        $driver = new DeepgramDriver('test-key');
        $utterances = $driver->mapUtterances([
            'results' => [
                'utterances' => [
                    ['channel' => 1, 'start' => 0.2, 'end' => 0.8, 'transcript' => 'How can I help?'],
                    ['channel' => 0, 'start' => 1.0, 'end' => 1.6, 'transcript' => 'I need a line.'],
                ],
            ],
        ], true);
        $doc = (new TranscriptDocument())->build([
            'src' => '1001',
            'src_name' => 'Ada',
            'dst' => '2002',
            'dst_name' => 'Ben',
            'kind' => 'call',
        ], $utterances);
        self::assertSame(1, $doc['dialog'][0]['party']);
        self::assertSame(0, $doc['dialog'][1]['party']);
        self::assertStringStartsWith('Callee · Ben 2002:', (string) $doc['transcript']);
        self::assertStringContainsString('Caller · Ada 1001: I need a line.', (string) $doc['transcript']);
    }

    /** @param list<int> $samples */
    private function wav(string $path, int $rate, array $samples): void
    {
        $pcm = pack('v*', ...$samples);
        $header = 'RIFF'
            . pack('V', 36 + strlen($pcm))
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            . 'data'
            . pack('V', strlen($pcm));
        file_put_contents($path, $header . $pcm);
    }
}
