<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;

/**
 * Sound of the part of a call an agent handled: one file per session, which starts when the agent starts,
 * so the times of the transcript fit. Kept apart from the call recordings, because it is removed together
 * with the texts of the call.
 */
final class AgentRecordings
{
    /** 8 kHz, 16 bit, one channel. */
    private const BYTES_PER_MS = 16;

    private const HEADER = 44;

    /** Shorter files hold no conversation. */
    private const MIN_MS = 1000;

    public function __construct(
        private readonly TenantMediaPaths $paths,
        private readonly RecordingDialplan $calls,
    ) {
    }

    /**
     * The organization's recording setting wins over the agent's.
     *
     * @param array<string, mixed> $agent row
     */
    public function wanted(string $tenantId, array $agent): bool
    {
        return match ($this->calls->master($tenantId)) {
            RecordingDialplan::MASTER_OFF => false,
            RecordingDialplan::MASTER_ALWAYS => true,
            default => AgentMemory::of($agent)['record'],
        };
    }

    /** Where the phone system writes; made ready for it. */
    public function prepareDir(string $tenantId): string
    {
        $dir = $this->dir($tenantId);
        $this->paths->allowAsteriskRecord($dir);

        return $dir;
    }

    /** @return list<string> what callers hear before recording starts, as the organization chose for all recordings */
    public function noticeApps(string $tenantId): array
    {
        return $this->calls->noticeApps($tenantId);
    }

    /** @return array{path: string, ms: int}|null */
    public function find(TenantContext $ctx, string $session): ?array
    {
        $file = $this->file((string) $ctx->tenantId(), $session);
        $size = $file !== null && is_file($file) ? (int) filesize($file) : 0;
        $ms = intdiv(max(0, $size - self::HEADER), self::BYTES_PER_MS);

        return $file !== null && $ms >= self::MIN_MS ? ['path' => $file, 'ms' => $ms] : null;
    }

    /** @param list<string> $sessions */
    public function forget(string $tenantId, array $sessions): void
    {
        foreach ($sessions as $s) {
            $file = $this->file($tenantId, $s);
            if ($file !== null && is_file($file)) {
                unlink($file);
            }
        }
    }

    public function forgetOlderThan(string $tenantId, int $time): void
    {
        foreach (glob($this->dir($tenantId) . '/*.wav') ?: [] as $file) {
            if ((int) @filemtime($file) < $time) {
                @unlink($file);
            }
        }
    }

    private function dir(string $tenantId): string
    {
        return $this->paths->tenantRoot($tenantId) . '/captainai/agent-calls';
    }

    private function file(string $tenantId, string $session): ?string
    {
        return preg_match('/^[0-9a-f-]{36}$/', $session) === 1 ? $this->dir($tenantId) . '/' . $session . '.wav' : null;
    }
}
