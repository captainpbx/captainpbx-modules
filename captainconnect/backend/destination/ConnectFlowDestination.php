<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Destination;

final class ConnectFlowDestination extends ConnectDestinationCategory
{
    protected function kind(): string
    {
        return 'flow';
    }

    public function label(): string
    {
        return 'Ask an app';
    }

    public function order(): int
    {
        return 60;
    }
}
