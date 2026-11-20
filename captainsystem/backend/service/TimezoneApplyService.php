<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Service;

use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ask the system agent to set the OS timezone. PHP never becomes root.
 * Tests never touch the host clock.
 */
final class TimezoneApplyService
{
    public function __construct(
        private readonly SystemAgent $agent,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly TenantMediaPaths $paths,
    ) {
    }

    /**
     * @return array{queued: bool, applied: bool, message: string, os_timezone: ?string}
     */
    public function apply(string $timezone): array
    {
        if ($this->environment === 'test') {
            return [
                'queued' => false,
                'applied' => false,
                'message' => 'Test environment does not change the host timezone.',
                'os_timezone' => $this->osTimezone(),
            ];
        }
        $this->writeDesired($timezone);
        $result = $this->agent->call('timezone.set', ['zone' => $timezone]);

        return [
            'queued' => false,
            'applied' => $result->ok,
            'message' => $result->ok
                ? $result->message
                : (string) ($result->error ?? 'Timezone apply failed'),
            'os_timezone' => $this->osTimezone(),
        ];
    }

    public function osTimezone(): ?string
    {
        $path = $this->paths->systemDesiredFile('timezone');
        if (!@is_file($path)) {
            return null;
        }
        $raw = trim((string) @file_get_contents($path));

        return $raw !== '' ? $raw : null;
    }

    private function writeDesired(string $timezone): void
    {
        $dir = $this->paths->systemDesiredDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $path = $this->paths->systemDesiredFile('timezone');
        @file_put_contents($path, $timezone . "\n");
        @chmod($path, 0644);
    }
}
