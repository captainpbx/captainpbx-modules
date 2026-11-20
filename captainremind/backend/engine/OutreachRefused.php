<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine;

/** A call the calling rules do not allow right now (or ever, when $retryAt is null). */
final class OutreachRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $retryAt = null,
    ) {
        parent::__construct('Call refused: ' . $reason);
    }
}
