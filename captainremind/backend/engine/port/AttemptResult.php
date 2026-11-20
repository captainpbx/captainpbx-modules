<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

/**
 * Final state of one call attempt.
 *
 * $result is a key result (e.g. "confirmed") or one of the engine results:
 * no_response, no_answer, busy, failed, machine, machine_message, wrong_person, lost.
 */
final readonly class AttemptResult
{
    public function __construct(
        public string $tenantId,
        public string $attemptId,
        public string $tag,
        public string $result,
        public string $keys,
        public bool $answered,
        public string $amd,
        public string $dialStatus,
        public string $linkedid,
        public int $seconds,
        public bool $isTest,
    ) {
    }

    /** A person heard the message (or at least picked up and was not a machine). */
    public function reachedPerson(): bool
    {
        return $this->answered && !in_array($this->result, ['machine', 'machine_message', 'lost', 'failed'], true);
    }
}
