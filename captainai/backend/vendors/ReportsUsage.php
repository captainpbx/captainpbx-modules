<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/** A vendor whose own usage numbers can be read, to check ours once a day. */
interface ReportsUsage extends AiVendor
{
    /**
     * @param array<string, mixed> $state what PreparesVoiceAgents::setup() returned
     * @return array{status: string, totals: array<string, int>} status is ok, no_access or error;
     *   totals per feature (transcription and voice_agent in seconds, speech in characters); a feature the vendor does not report is left out
     */
    public function usageDay(string $apiKey, string $day, array $state = []): array;
}
