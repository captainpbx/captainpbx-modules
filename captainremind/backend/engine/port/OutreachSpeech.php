<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine\Port;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/** Turns text into a playable sound path, cached by text and voice. */
interface OutreachSpeech
{
    public function available(TenantContext $ctx): bool;

    /** @return list<array{id: string, label: string, language: string, gender?: string}> */
    public function voices(): array;

    /** Absolute sound path without extension, or null when speech is unavailable or failed. */
    public function render(TenantContext $ctx, string $text, string $voice): ?string;

    /** Absolute WAV path for a cached clip id (the hash), for previews. */
    public function clipPath(TenantContext $ctx, string $hash): ?string;

    public function hashFor(string $text, string $voice): string;

    /** Total characters synthesized since $sinceUtc (for usage figures). */
    public function charsSince(TenantContext $ctx, string $sinceUtc): int;
}
