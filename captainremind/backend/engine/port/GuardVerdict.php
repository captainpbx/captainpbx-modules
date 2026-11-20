<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

final readonly class GuardVerdict
{
    /**
     * @param string $reason empty when allowed; otherwise window, suppressed, daily_cap, international, invalid_number
     * @param string|null $retryAt UTC time the call may be tried again (window and cap), null when it never can
     */
    public function __construct(
        public bool $allowed,
        public string $reason = '',
        public ?string $retryAt = null,
    ) {
    }
}
