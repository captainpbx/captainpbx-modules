<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

/** Voices offered in the list. Any other voice name of the vendor can still be typed in. */
final class AgentVoices
{
    /** @var list<array{id: string, name: string, language: string}> */
    public const ALL = [
        ['id' => 'aura-2-thalia-en', 'name' => 'Thalia', 'language' => 'en'],
        ['id' => 'aura-2-andromeda-en', 'name' => 'Andromeda', 'language' => 'en'],
        ['id' => 'aura-2-helena-en', 'name' => 'Helena', 'language' => 'en'],
        ['id' => 'aura-2-apollo-en', 'name' => 'Apollo', 'language' => 'en'],
        ['id' => 'aura-2-arcas-en', 'name' => 'Arcas', 'language' => 'en'],
        ['id' => 'aura-2-celeste-es', 'name' => 'Celeste', 'language' => 'es'],
        ['id' => 'aura-2-estrella-es', 'name' => 'Estrella', 'language' => 'es'],
        ['id' => 'aura-2-nestor-es', 'name' => 'Nestor', 'language' => 'es'],
    ];
}
