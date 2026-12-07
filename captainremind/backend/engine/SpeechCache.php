<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Engine;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Media\SpeechSynthesizer;
use CaptainPbx\CaptainCore\Media\SpeechUsageSource;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachSpeech;

/**
 * Clips are made once per (voice, text) and reused. Most of a reminder script is the same for every
 * person, so usually only the sentence with the name and time needs new audio.
 */
final class SpeechCache implements OutreachSpeech
{
    public function __construct(
        private readonly SpeechSynthesizer $speech,
        private readonly TenantMediaPaths $paths,
        private readonly RecordsFactory $factory,
        private readonly Connection $connection,
        private readonly Clock $clock,
    ) {
    }

    public function available(TenantContext $ctx): bool
    {
        return $this->speech->available($ctx->tenantId());
    }

    public function voices(): array
    {
        return $this->speech->voices();
    }

    public function hashFor(string $text, string $voice): string
    {
        return substr(hash('sha256', $voice . "\n" . trim($text)), 0, 40);
    }

    public function render(TenantContext $ctx, string $text, string $voice): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return null;
        }
        $hash = $this->hashFor($text, $voice);
        $wav = $this->dir($ctx) . '/' . $hash . '.wav';
        $rows = $this->factory->tenant('outreach_speech_cache', $ctx);
        $existing = $rows->where(['hash' => $hash])[0] ?? null;
        if (is_file($wav)) {
            $this->paths->allowAsteriskPlayback($wav);
            if ($existing !== null) {
                $rows->update((string) $existing['id'], ['last_used_at' => $this->now()]);
            }

            return substr($wav, 0, -4);
        }
        $speech = $this->speech instanceof SpeechUsageSource ? $this->speech->forSource('captainremind', 'speech_clip', $hash) : $this->speech;
        if (!$speech->synthesize($ctx->tenantId(), $text, $voice, $wav)) {
            return null;
        }
        $this->paths->allowAsteriskPlayback($wav);
        if ($existing === null) {
            $rows->insert([
                'hash' => $hash,
                'voice' => substr($voice, 0, 64),
                'path' => $wav,
                'chars' => mb_strlen($text),
                'last_used_at' => $this->now(),
            ]);
        } else {
            $rows->update((string) $existing['id'], ['last_used_at' => $this->now(), 'path' => $wav]);
        }

        return substr($wav, 0, -4);
    }

    public function clipPath(TenantContext $ctx, string $hash): ?string
    {
        if (preg_match('/^[a-f0-9]{40}$/', $hash) !== 1) {
            return null;
        }
        $wav = $this->dir($ctx) . '/' . $hash . '.wav';

        return is_file($wav) ? $wav : null;
    }

    public function charsSince(TenantContext $ctx, string $sinceUtc): int
    {
        $row = $this->connection->selectOne(
            'SELECT COALESCE(SUM(chars), 0) AS c FROM outreach_speech_cache WHERE tenant_id = ? AND created_at >= ?',
            [$ctx->tenantId(), $sinceUtc],
        );

        return (int) ($row['c'] ?? 0);
    }

    /** Remove clips not used for $days days. */
    public function prune(TenantContext $ctx, int $days): int
    {
        $rows = $this->factory->tenant('outreach_speech_cache', $ctx);
        $before = $this->clock->now()->modify('-' . max(1, $days) . ' days')->format('Y-m-d H:i:s');
        $old = $rows->filter([['last_used_at', '<', $before]], 'last_used_at', 'ASC', 1000);
        foreach ($old as $row) {
            $path = (string) $row['path'];
            if ($path !== '' && str_starts_with($path, $this->dir($ctx) . '/') && is_file($path)) {
                @unlink($path);
            }
            $rows->forceDelete((string) $row['id']);
        }

        return count($old);
    }

    private function dir(TenantContext $ctx): string
    {
        return $this->paths->tenantRoot($ctx->tenantId()) . '/outreach/speech';
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
