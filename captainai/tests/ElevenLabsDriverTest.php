<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Tests;

use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use CaptainPbx\Modules\CaptainAi\Transcription\ElevenLabsDriver;
use CaptainPbx\Modules\CaptainAi\Vendors\AiVendors;
use PHPUnit\Framework\TestCase;

final class ElevenLabsDriverTest extends TestCase
{
    private ElevenLabsDriver $driver;

    protected function setUp(): void
    {
        $this->driver = new ElevenLabsDriver('test-key');
    }

    public function testFactoryKnowsTheDriver(): void
    {
        self::assertSame('elevenlabs', (new AiVendors())->transcription('elevenlabs')->transcriber('k')->id());
    }

    public function testStereoCallUsesChannelsAndNoEdit(): void
    {
        $f = $this->driver->buildFields(['model' => 'scribe_v2', 'language' => 'pt-BR', 'multichannel' => true, 'diarize' => false, 'sentiment' => true]);
        self::assertSame('true', $f['use_multi_channel']);
        self::assertSame('combined', $f['multichannel_output_style']);
        self::assertSame('pt', $f['language_code']);
        self::assertArrayNotHasKey('transcript_edit', $f, 'The vendor refuses an edit on a stereo file.');
        self::assertArrayNotHasKey('diarize', $f);
        self::assertArrayNotHasKey('detect_speaker_roles', $f);
    }

    public function testMixedAudioDiarizesAndAsksForTheEdit(): void
    {
        $f = $this->driver->buildFields(['language' => '', 'diarize' => true, 'sentiment' => true]);
        self::assertSame('scribe_v2', $f['model_id']);
        self::assertSame('true', $f['diarize']);
        self::assertArrayNotHasKey('language_code', $f, 'Empty language means detect it.');
        self::assertArrayNotHasKey('use_multi_channel', $f);
        self::assertNotSame('', $f['transcript_edit']);
        self::assertLessThanOrEqual(2000, strlen($f['transcript_edit']));
    }

    public function testCombinedStereoBodyBecomesCallerAndCalleeLines(): void
    {
        $r = $this->driver->result([
            'text' => 'Hello, this is Ann. Hi Ann.',
            'transcription_id' => 'tr-1',
            'audio_duration_secs' => 20.0,
            'words' => [
                ['text' => 'Hello', 'start' => 0.1, 'end' => 0.4, 'type' => 'word', 'channel_index' => 0],
                ['text' => ' ', 'start' => 0.4, 'end' => 0.5, 'type' => 'spacing', 'channel_index' => 0],
                ['text' => ',', 'start' => 0.4, 'end' => 0.4, 'type' => 'word', 'channel_index' => 0],
                ['text' => 'this', 'start' => 0.5, 'end' => 0.7, 'type' => 'word', 'channel_index' => 0],
                ['text' => '(laughs)', 'start' => 0.7, 'end' => 0.9, 'type' => 'audio_event', 'channel_index' => 0],
                ['text' => 'is', 'start' => 0.9, 'end' => 1.0, 'type' => 'word', 'channel_index' => 0],
                ['text' => 'Ann.', 'start' => 1.1, 'end' => 1.4, 'type' => 'word', 'channel_index' => 0],
                ['text' => 'Hi', 'start' => 2.0, 'end' => 2.2, 'type' => 'word', 'channel_index' => 1],
                ['text' => 'Ann.', 'start' => 2.3, 'end' => 2.6, 'type' => 'word', 'channel_index' => 1],
                ['text' => 'Bye.', 'start' => 9.0, 'end' => 9.3, 'type' => 'word', 'channel_index' => 1],
            ],
        ], true, true, 10);

        self::assertTrue($r['success']);
        self::assertSame('tr-1', $r['request_id']);
        self::assertSame(10, $r['usage_seconds'], 'The file length counts once, not per channel.');
        self::assertNull($r['summary']);
        self::assertNull($r['sentiment_overall']);
        $u = $r['utterances'];
        self::assertCount(3, $u, 'A long pause starts a new line.');
        self::assertSame(['caller', 'a', 'Hello, this is Ann.'], [$u[0]['speaker'], $u[0]['party'], $u[0]['text']]);
        self::assertSame(['callee', 'b', 'Hi Ann.'], [$u[1]['speaker'], $u[1]['party'], $u[1]['text']]);
        self::assertSame(0.1, $u[0]['start']);
        self::assertSame(1.4, $u[0]['end']);
        self::assertSame('Bye.', $u[2]['text']);
    }

    public function testSeparateChunksGiveTheSameLines(): void
    {
        $u = $this->driver->mapUtterances(['transcripts' => [
            ['channel_index' => 1, 'words' => [['text' => 'Hi', 'start' => 2.0, 'end' => 2.2, 'type' => 'word']]],
            ['channel_index' => 0, 'words' => [['text' => 'Hello', 'start' => 0.1, 'end' => 0.4, 'type' => 'word']]],
        ]]);
        self::assertSame(['a', 'b'], array_column($u, 'party'));
        self::assertSame(['Hello', 'Hi'], array_column($u, 'text'));
    }

    public function testDiarizedSpeakersStayLabels(): void
    {
        $u = $this->driver->mapUtterances(['words' => [
            ['text' => 'Hi', 'start' => 0.0, 'end' => 0.2, 'type' => 'word', 'speaker_id' => 'speaker_0'],
            ['text' => 'Hello', 'start' => 0.3, 'end' => 0.6, 'type' => 'word', 'speaker_id' => 'speaker_1'],
        ]]);
        self::assertSame(['S0', 'S1'], array_column($u, 'speaker'));
        self::assertArrayNotHasKey('party', $u[0]);
    }

    public function testSpeakerRolesMapToParties(): void
    {
        $u = $this->driver->mapUtterances(['words' => [
            ['text' => 'Thanks', 'start' => 0.0, 'end' => 0.2, 'type' => 'word', 'speaker_id' => 'agent'],
            ['text' => 'Sure', 'start' => 0.3, 'end' => 0.6, 'type' => 'word', 'speaker_id' => 'customer'],
        ]]);
        self::assertSame(['b', 'a'], array_column($u, 'party'));
    }

    public function testTextWithoutWordsIsOneLine(): void
    {
        $r = $this->driver->result(['text' => 'Please call me back.', 'audio_duration_secs' => 7.4], false, true, null);
        self::assertSame(7, $r['usage_seconds']);
        self::assertCount(1, $r['utterances']);
        self::assertSame(['A', 0.0, 7.0, 'Please call me back.'], [
            $r['utterances'][0]['speaker'], $r['utterances'][0]['start'], $r['utterances'][0]['end'], $r['utterances'][0]['text'],
        ]);
    }

    public function testEditGivesSummaryAndLineSentiment(): void
    {
        $edit = "```json\n" . json_encode([
            'summary' => 'Caller wants the invoice resent.',
            'sentences' => [
                ['text' => 'Hi, it is Bob.', 'sentiment' => 'neutral'],
                ['text' => 'The invoice never came, this is annoying!', 'sentiment' => 'negative'],
                ['text' => 'Please send it again.', 'sentiment' => 'negative'],
                ['text' => 'Unknown', 'sentiment' => 'angry'],
            ],
        ]) . "\n```";
        $body = [
            'text' => '…',
            'words' => [
                ['text' => 'Hi,', 'start' => 0.0, 'end' => 0.2, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'it', 'start' => 0.3, 'end' => 0.4, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'is', 'start' => 0.4, 'end' => 0.5, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'Bob.', 'start' => 0.5, 'end' => 0.8, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'The', 'start' => 3.0, 'end' => 3.1, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'invoice', 'start' => 3.1, 'end' => 3.5, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'never', 'start' => 3.5, 'end' => 3.7, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'came,', 'start' => 3.7, 'end' => 3.9, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'this', 'start' => 4.0, 'end' => 4.1, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'is', 'start' => 4.1, 'end' => 4.2, 'type' => 'word', 'speaker_id' => 'speaker_0'],
                ['text' => 'annoying!', 'start' => 4.2, 'end' => 4.6, 'type' => 'word', 'speaker_id' => 'speaker_0'],
            ],
            'edited_transcript' => ['kind' => 'transcript', 'text' => '…', 'edited_text' => $edit],
        ];
        $r = $this->driver->result($body, false, true, 5);
        self::assertSame('Caller wants the invoice resent.', $r['summary']);
        self::assertSame(['neutral', 'negative'], array_column($r['utterances'], 'sentiment'));
        self::assertSame('negative', $r['sentiment_overall']);

        $off = $this->driver->result($body, false, false, 5);
        self::assertSame('Caller wants the invoice resent.', $off['summary'], 'The summary stays when sentiment is off.');
        self::assertNull($off['sentiment_overall']);

        $doc = (new TranscriptDocument())->build(['summary' => $r['summary'], 'provider' => 'elevenlabs', 'kind' => 'voicemail'], $r['utterances']);
        self::assertSame('Caller wants the invoice resent.', $doc['summary']);
    }

    public function testFailedOrBrokenEditLeavesSummaryEmpty(): void
    {
        self::assertSame(['summary' => null, 'sentences' => []], $this->driver->parseEdit(['edited_transcript' => ['kind' => 'error', 'error_type' => 'edit_failed', 'message' => 'x']]));
        self::assertSame(['summary' => null, 'sentences' => []], $this->driver->parseEdit(['edited_transcript' => ['kind' => 'transcript', 'edited_text' => 'Sorry, I cannot.']]));
        self::assertSame(['summary' => null, 'sentences' => []], $this->driver->parseEdit(['edited_transcript' => ['kind' => 'transcript', 'edited_text' => '{not json}']]));
        self::assertSame(['summary' => null, 'sentences' => []], $this->driver->parseEdit(['text' => 'no edit']));
    }

    public function testUsageSeconds(): void
    {
        self::assertSame(12, $this->driver->usageSeconds(['audio_duration_secs' => 99], 12, true));
        self::assertSame(15, $this->driver->usageSeconds(['audio_duration_secs' => 30.0], null, true));
        self::assertSame(30, $this->driver->usageSeconds(['audio_duration_secs' => 30.0], null, false));
        self::assertSame(4, $this->driver->usageSeconds(['words' => [['text' => 'x', 'start' => 3.0, 'end' => 3.6, 'type' => 'word']]], null, false));
        self::assertSame(1, $this->driver->usageSeconds([], null, false));
    }

    public function testWavSecondsReadsTheHeader(): void
    {
        $path = sys_get_temp_dir() . '/el-' . bin2hex(random_bytes(4)) . '.wav';
        $pcm = str_repeat("\0\0\0\0", 8000 * 3);
        $header = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 2, 8000, 32000, 4, 16)
            . 'data' . pack('V', strlen($pcm));
        file_put_contents($path, $header . $pcm);
        self::assertSame(3, ElevenLabsDriver::wavSeconds($path));
        file_put_contents($path, substr($header, 0, -4) . pack('V', 0xFFFFFFFF) . $pcm);
        self::assertSame(3, ElevenLabsDriver::wavSeconds($path), 'An unclosed recording uses the file size.');
        file_put_contents($path, 'not a wav');
        self::assertNull(ElevenLabsDriver::wavSeconds($path));
        @unlink($path);
    }

    public function testLanguageAndKeyStatus(): void
    {
        self::assertSame('zh', ElevenLabsDriver::languageCode('zh-CN'));
        self::assertSame('en', ElevenLabsDriver::languageCode('en'));
        self::assertSame('', ElevenLabsDriver::languageCode('auto detect'));
        self::assertSame('ok', ElevenLabsDriver::keyStatus(200, '{}'));
        self::assertSame('ok', ElevenLabsDriver::keyStatus(401, '{"detail":{"status":"missing_permissions"}}'));
        self::assertSame('no_access', ElevenLabsDriver::keyStatus(401, '{"detail":{"status":"invalid_api_key"}}'));
        self::assertSame('error', ElevenLabsDriver::keyStatus(500, ''));
    }

    public function testMissingKeyFailsWithoutACall(): void
    {
        $r = (new ElevenLabsDriver(''))->transcribe('/nope.wav', []);
        self::assertFalse($r['success']);
        self::assertSame(0, $r['usage_seconds']);
    }
}
