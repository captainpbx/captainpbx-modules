<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiSpeech;

/** Records the fixed lines of agents ahead of time. Until a line is recorded a standard sound plays. */
final class AgentLines
{
    /** Standard sounds, played one after the other. */
    private const SOUNDS = ['wait' => 'one-moment-please', 'hold' => 'one-moment-please', 'sorry' => 'im-sorry', 'bye' => 'im-sorry&please-try-call-later&goodbye'];

    private const RETRY_SECONDS = 3600;

    public function __construct(
        private readonly Connection $db,
        private readonly TenantMediaPaths $paths,
        private readonly CaptainAiSpeech $speech,
        private readonly AppLogger $log,
    ) {
    }

    /** @param array<string, mixed> $agent row */
    public function play(TenantContext $ctx, array $agent, string $line): string
    {
        $file = substr($this->file($ctx, $agent, $line), 0, -4);

        // The recording may be made after the dialplan was written.
        return 'ExecIf($["${STAT(e,' . $file . '.wav)}" = "1"]?Playback(' . $file . '):Playback(' . self::SOUNDS[$line] . '))';
    }

    /**
     * The recording as 8 kHz 16-bit samples, base64, for the bridge. Empty when there is none.
     *
     * @param array<string, mixed> $agent row
     */
    public function samples(TenantContext $ctx, array $agent, string $line): string
    {
        $file = $this->file($ctx, $agent, $line);
        $wav = is_file($file) ? (string) file_get_contents($file, false, null, 0, 400000) : '';
        // Only plain 8 kHz mono 16-bit, which is what Asterisk plays too.
        if (substr($wav, 0, 4) !== 'RIFF' || substr($wav, 20, 8) !== pack('vvV', 1, 1, 8000)) {
            return '';
        }
        $at = strpos($wav, 'data', 36);

        return $at === false ? '' : base64_encode(substr($wav, $at + 8));
    }

    /** Records what is missing, a few at a time. */
    public function prepare(int $limit = 8): int
    {
        $made = 0;
        foreach ($this->db->select('SELECT * FROM captainai_agents WHERE enabled = 1 ORDER BY updated_at DESC') as $agent) {
            $ctx = TenantContext::forTenant((string) $agent['tenant_id']);
            $ready = null;
            $speech = $this->speech->forAgent((string) $agent['id'], (string) $agent['language']);
            $sound = $speech->agentSound((string) $agent['voice']);
            foreach (AgentHandoff::RECORDED as $line) {
                $file = $this->file($ctx, $agent, $line);
                // Recorded again when the platform changes vendor; the old one plays until then.
                if ((is_file($file) && ($sound === '' || @file_get_contents($file . '.by') === $sound)) || (is_file($file . '.failed') && time() - (int) filemtime($file . '.failed') < self::RETRY_SECONDS)) {
                    continue;
                }
                $ready ??= $speech->available((string) $agent['tenant_id']);
                if (!$ready) {
                    break;
                }
                if (--$limit < 0) {
                    return $made;
                }
                $made += (int) $this->record($ctx, $agent, $line, $file, $speech, $sound);
            }
        }

        return $made;
    }

    /** @param array<string, mixed> $agent row */
    private function record(TenantContext $ctx, array $agent, string $line, string $file, CaptainAiSpeech $speech, string $sound): bool
    {
        try {
            $this->paths->ensureDir(dirname($file));
            if ($speech->synthesize((string) $ctx->tenantId(), AgentHandoff::text($agent, $line), (string) $agent['voice'], $file)) {
                $this->paths->allowAsteriskPlayback($file);
                file_put_contents($file . '.by', $sound);
                @unlink($file . '.failed');

                return true;
            }
            touch($file . '.failed');
        } catch (\Throwable $e) {
            $this->log->error('captainai', 'agent', 'A line of an agent was not recorded: ' . $e->getMessage(), ['tenant_id' => (string) $ctx->tenantId()]);
        }

        return false;
    }

    /** @param array<string, mixed> $agent row */
    private function file(TenantContext $ctx, array $agent, string $line): string
    {
        $name = substr(hash('sha256', "agent-voice\n" . $agent['language'] . "\n" . $agent['voice'] . "\n" . AgentHandoff::text($agent, $line)), 0, 40);

        return $this->paths->tenantRoot((string) $ctx->tenantId()) . '/captainai/lines/' . $name . '.wav';
    }
}
