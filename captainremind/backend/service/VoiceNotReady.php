<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

/** A required sentence could not be turned into audio (speech is off, over its limit, or failing). */
final class VoiceNotReady extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Voice not ready');
    }
}
