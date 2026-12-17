<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/**
 * One AI vendor. Captain AI only talks to vendors through this interface and the job interfaces
 * (TranscribesAudio, SpeaksText, RunsVoiceAgents, ReportsUsage). Nothing outside this folder and the
 * vendor's own engine files may name a vendor. To add one: write a class here and list it in AiVendors.
 */
interface AiVendor
{
    /** Stable id saved with every vendor row and usage record, for example "deepgram". */
    public function id(): string;

    public function name(): string;

    /** One line for the vendor list on the platform screen. */
    public function blurb(): string;

    /** "ok", "no_access" or "error". Read only. */
    public function checkKey(string $apiKey): string;
}
