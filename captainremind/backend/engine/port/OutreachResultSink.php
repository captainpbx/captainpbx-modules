<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

/** Implemented by the feature that placed the call; told once per attempt when it is over. */
interface OutreachResultSink
{
    public function attemptFinished(AttemptResult $result): void;
}
