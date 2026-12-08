<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

/**
 * One automated call: who to ring, what to play, and what each key does.
 *
 * Playlists are lists of absolute sound paths without extension (as Asterisk Playback expects).
 * Key actions:
 *   result   - record the result and hang up after the reply
 *   confirm  - ask for the same key again before recording the result (used for cancel)
 *   transfer - record the result, play the reply, then Dial Local/$xfer so the person stays on the line
 *              ($xfer is "exten@context"; $target remains "context^exten^1" for events)
 *   repeat   - play the message again
 */
final readonly class CallRequest
{
    /**
     * @param list<string> $main
     * @param list<string> $menu
     * @param array<string, array{action: string, result?: string, reply?: list<string>, confirm?: list<string>, target?: string, xfer?: string}> $keys
     * @param list<string> $noInput
     * @param array{expect: string, play: list<string>, fail: list<string>}|null $gate
     * @param array{mode: string, play: list<string>} $machine
     * @param array{timezone: string, days: list<int>, start: string, end: string}|null $window
     */
    public function __construct(
        public string $tenantId,
        public string $tag,
        public string $number,
        public string $dialKind = 'pstn',
        public ?string $callerId = null,
        public string $callerName = '',
        public string $language = 'en',
        public array $main = [],
        public array $menu = [],
        public array $keys = [],
        public array $noInput = [],
        public ?array $gate = null,
        public array $machine = ['mode' => 'hangup', 'play' => []],
        public ?string $notBefore = null,
        public bool $isTest = false,
        public ?array $window = null,
        public int $dailyCap = 1,
        public bool $allowInternational = false,
        public ?string $homeCountryCode = null,
        public int $ringSeconds = 40,
    ) {
    }
}
