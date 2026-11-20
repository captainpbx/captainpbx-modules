<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups;

final class Module
{
    public const ID = 'groups';

    public const GENERAL_KEY = 'general';

    /** @var list<array{key: string, name: string, description: string}> */
    public const SEED = [
        ['key' => 'general', 'name' => 'Organization-wide', 'description' => 'Default team for the whole organization'],
        ['key' => 'reception', 'name' => 'Reception', 'description' => 'Front desk'],
        ['key' => 'sales', 'name' => 'Sales', 'description' => 'Sales'],
        ['key' => 'support', 'name' => 'Support', 'description' => 'Support'],
        ['key' => 'finance', 'name' => 'Finance', 'description' => 'Finance'],
        ['key' => 'engineering', 'name' => 'Engineering (R&D)', 'description' => 'Engineering'],
        ['key' => 'office', 'name' => 'Office', 'description' => 'Office staff'],
    ];
}
