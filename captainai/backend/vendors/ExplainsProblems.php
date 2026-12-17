<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/** A vendor that can say why it refuses to work. Asked only after a call failed or when an operator tests the key. */
interface ExplainsProblems extends AiVendor
{
    public const NO_CREDITS = 'no_credits';

    public const BAD_KEY = 'bad_key';

    public const BUSY = 'busy';

    /** One of the constants above, or an empty text when nothing is wrong or the reason is unknown. */
    public function whyRefused(string $apiKey): string;
}
