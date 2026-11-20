<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Destination;

final class ConnectListenDestination extends ConnectDestinationCategory
{
    protected function kind(): string
    {
        return 'listen';
    }

    public function label(): string
    {
        return 'Stream call audio to an app';
    }

    public function order(): int
    {
        return 62;
    }
}
