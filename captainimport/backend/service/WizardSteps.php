<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

final class WizardSteps
{
    /** @var list<string> */
    public const KEYS = [
        'start',
        'source',
        'found',
        'stage',
        'teams',
        'people',
        'desks',
        'contacts',
        'favorites',
        'sounds',
        'trunks',
        'outbound',
        'handling',
        'inbound',
        'voicemail_messages',
        'history',
        'golive',
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function needs(): array
    {
        return [
            'start' => [],
            'source' => ['start'],
            'found' => ['source'],
            'stage' => ['found'],
            'teams' => ['stage'],
            'people' => ['teams'],
            'desks' => ['people'],
            'contacts' => ['people', 'desks'],
            'favorites' => ['desks', 'contacts'],
            'sounds' => ['found'],
            'trunks' => ['found'],
            'outbound' => ['desks', 'trunks'],
            'handling' => ['desks', 'sounds'],
            'inbound' => ['trunks', 'handling'],
            'voicemail_messages' => ['desks'],
            'history' => ['desks', 'trunks'],
            'golive' => ['found'],
        ];
    }

    public static function isHistory(string $stepKey): bool
    {
        return in_array($stepKey, ['voicemail_messages', 'history'], true);
    }

    public static function after(string $stepKey): ?string
    {
        $i = array_search($stepKey, self::KEYS, true);
        if (!is_int($i) || !isset(self::KEYS[$i + 1])) {
            return null;
        }

        return self::KEYS[$i + 1];
    }
}
