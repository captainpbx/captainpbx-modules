<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class HistoryDisk
{
    public const MARGIN = 268435456;

    public static function belowMargin(float|false $free, int $margin = self::MARGIN): bool
    {
        return $free !== false && $free < $margin;
    }
}
