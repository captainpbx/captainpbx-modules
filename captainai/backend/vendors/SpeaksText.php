<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/** A vendor that turns text into speech for prompts and messages. */
interface SpeaksText extends AiVendor
{
    /**
     * Voices for prompts. Null when the vendor could not be reached (the caller keeps the last good list).
     *
     * @return list<array{id: string, label: string, language: string, gender?: string}>|null
     */
    public function speechVoices(string $apiKey): ?array;

    /**
     * 8 kHz 16-bit mono WAV, which Asterisk plays without converting.
     *
     * @return array{ok: bool, audio: string, http: int, error: string, request_id: ?string, maybe_billed: bool}
     */
    public function speak(string $apiKey, string $voice, string $text): array;
}
