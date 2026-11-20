<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Destination;

final class ConnectLookupDestination extends ConnectDestinationCategory
{
    protected function kind(): string
    {
        return 'lookup';
    }

    public function label(): string
    {
        return 'Look up caller, then continue';
    }

    public function order(): int
    {
        return 61;
    }
}
