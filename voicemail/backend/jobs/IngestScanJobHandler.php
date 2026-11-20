<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Jobs;

use CaptainPbx\Modules\Voicemail\Service\VoicemailIngestService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class IngestScanJobHandler implements JobHandler
{
    public function __construct(
        private readonly VoicemailIngestService $ingest,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'voicemail-ingest-scan';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $result = $this->ingest->scanAll();

        return sprintf('scanned=%d ingested=%d', $result['scanned'], $result['ingested']);
    }
}
