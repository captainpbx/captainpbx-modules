<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Config\UserDialplanPush;
use CaptainPbx\CaptainCore\Logging\AppLogger;

/**
 * Write generated conf and reload dialplan only. Portal users never get apply permission.
 */
final class LiveDialplanPush implements UserDialplanPush
{
    public function __construct(
        private readonly ConfigurationManager $config,
        private readonly AmiClient $ami,
        private readonly AppLogger $log,
    ) {
    }

    public function push(): bool
    {
        try {
            $this->config->apply();
            $this->ami->reloadDialplan();
            $this->log->info('Asterisk', 'dialplan.live', 'User settings pushed to live dialplan');

            return true;
        } catch (\Throwable $e) {
            $this->log->warning('Asterisk', 'dialplan.live', 'Live dialplan push failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
