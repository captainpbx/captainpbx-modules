<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

final class CoachMode
{
    public const LISTEN = 'listen';
    public const WHISPER = 'whisper';
    public const BARGE = 'barge';

    public static function normalize(string $mode): string
    {
        $mode = strtolower(trim($mode));
        if ($mode === 'monitor' || $mode === 'spy') {
            return self::LISTEN;
        }

        return match ($mode) {
            self::WHISPER, self::BARGE => $mode,
            default => self::LISTEN,
        };
    }

    /** Quiet ChanSpy flags. Listen = hear only; whisper = agent hears supervisor; barge = both hear supervisor. */
    public static function chanSpyOptions(string $mode): string
    {
        return match (self::normalize($mode)) {
            self::WHISPER => 'qwE',
            self::BARGE => 'qBE',
            default => 'qE',
        };
    }
}
