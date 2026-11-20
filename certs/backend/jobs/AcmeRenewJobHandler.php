<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Certs\Jobs;

use CaptainPbx\Modules\Certs\Service\CertsService;
use CaptainPbx\CaptainCore\Jobs\JobHandler;

final class AcmeRenewJobHandler implements JobHandler
{
    public function __construct(
        private readonly CertsService $certs,
    ) {
    }

    public function jobTypeId(): string
    {
        return 'certs-acme-renew';
    }

    public function handle(string $runId, string $scopeKey): string
    {
        $result = $this->certs->renewDue();

        return sprintf(
            'renewed=%d skipped=%d errors=%d',
            $result['renewed'],
            $result['skipped'],
            count($result['errors']),
        );
    }
}
