<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcription;

interface AiSttDriver
{
    public function id(): string;

    /**
     * @param array{model?: string, language?: string, diarize?: bool, multichannel?: bool, sentiment?: bool} $options
     * @return array{
     *   success: bool,
     *   utterances: list<array{speaker: string, start: float, end: float, text: string, sentiment?: string}>,
     *   usage_seconds: int,
     *   maybe_billed?: bool,
     *   request_id?: ?string,
     *   sentiment_overall?: string|null,
     *   summary?: string|null,
     *   raw?: mixed,
     *   error?: string
     * }
     */
    public function transcribe(string $audioPath, array $options): array;
}
