<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Service;

use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Telephony\IvrCallPath;

/**
 * CDR cradle joins IVR steps through the Captain Core port - never import CDR from IVR.
 */
final class DatabaseIvrCallPath implements IvrCallPath
{
    public function __construct(
        private readonly IvrPathEventService $paths,
        private readonly CurrentTenant $current,
    ) {
    }

    public function stepsForLinkedid(string $linkedid): array
    {
        $linkedid = trim($linkedid);
        if ($linkedid === '' || !$this->current->context()->isTenant()) {
            return [];
        }

        return $this->paths->stepsForCradle($linkedid);
    }
}
