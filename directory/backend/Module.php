<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory;

final class Module
{
    public const ID = 'directory';

    public const FAVORITES_SOFT = 200;

    public const FAVORITES_HARD = 500;

    public const FAVORITES_BLF_SLICE = 40;

    /** Max people copied from a team into Favorites in one action (same budget as BLF lamps). */
    public const FAVORITES_TEAM_COPY = 40;

    /** Office starter pack (everyone). Leaves room for a team pack and personal stars. */
    public const STARTER_OFFICE_MAX = 15;

    /** Team starter pack. Combined apply with the office pack still stops at STARTER_APPLY_MAX. */
    public const STARTER_TEAM_MAX = 40;

    /** Names copied into empty Favorites from published packs (same as BLF lamps). */
    public const STARTER_APPLY_MAX = 40;

    public const PAGE_DEFAULT = 50;

    public const PAGE_MAX = 100;

    /**
     * @return array{
     *   office_starter: int,
     *   team_starter: int,
     *   starter_apply: int,
     *   favorites_soft: int,
     *   favorites_hard: int,
     *   favorites_blf: int
     * }
     */
    public static function publicCaps(): array
    {
        return [
            'office_starter' => self::STARTER_OFFICE_MAX,
            'team_starter' => self::STARTER_TEAM_MAX,
            'starter_apply' => self::STARTER_APPLY_MAX,
            'favorites_soft' => self::FAVORITES_SOFT,
            'favorites_hard' => self::FAVORITES_HARD,
            'favorites_blf' => self::FAVORITES_BLF_SLICE,
        ];
    }
}
