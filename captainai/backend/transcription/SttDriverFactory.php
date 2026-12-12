<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcription;

use RuntimeException;

class SttDriverFactory
{
    public function make(string $driver, string $apiKey): AiSttDriver
    {
        return match ($driver) {
            'deepgram' => new DeepgramDriver($apiKey),
            'elevenlabs' => new ElevenLabsDriver($apiKey),
            default => throw new RuntimeException('Unsupported driver'),
        };
    }
}
