<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

/** The service that runs AGI scripts (captain-scripts). */
interface ScriptRunner
{
    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null null when the service does not answer
     */
    public function ask(array $request, int $seconds = 5): ?array;
}
