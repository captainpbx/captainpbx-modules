<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Http\ConflictException;

/** One change at a time: the test and the live system share folders. */
final class ForgeLock
{
    public function __construct(
        private readonly ConfigurationManager $config,
    ) {
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $dir = rtrim($this->config->outputDirectory(), '/') . '-check';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the check folder');
        }
        $lock = fopen($dir . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ConflictException('Another change is being applied. Try again in a moment.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
