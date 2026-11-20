<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Destination;

final class ConnectTalkDestination extends ConnectDestinationCategory
{
    protected function kind(): string
    {
        return 'talk';
    }

    public function label(): string
    {
        return 'Let an app talk with the caller';
    }

    public function order(): int
    {
        return 63;
    }
}
