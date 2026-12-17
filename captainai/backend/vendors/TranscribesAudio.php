<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

use CaptainPbx\Modules\CaptainAi\Transcription\AiSttDriver;

/** A vendor that turns recordings into text. */
interface TranscribesAudio extends AiVendor
{
    /** @return list<string> transcription models, the first is the default */
    public function transcriptionModels(): array;

    public function transcriber(string $apiKey): AiSttDriver;
}
