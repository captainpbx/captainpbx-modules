<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Jobs;

use CaptainPbx\Modules\Voicemail\Service\EmailSendService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class EmailSendJobHandler implements JobHandler
{
    public function __construct(
        private readonly EmailSendService $email,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'voicemail-email-send';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $result = $this->email->retryPending();

        return sprintf('sent=%d failed=%d', $result['sent'], $result['failed']);
    }
}
