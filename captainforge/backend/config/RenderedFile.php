<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

final readonly class RenderedFile
{
    /**
     * @param string $general own [general] lines that Asterisk must read before ours
     * @param string $rest everything else, read after ours
     * @param list<array{code: string, line: int, name: string}> $problems
     */
    public function __construct(
        public string $general,
        public string $rest,
        public array $problems,
    ) {
    }
}
