<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\Modules\CaptainAi\Agent\AgentJourney;
use CaptainPbx\Modules\CaptainAi\Agent\AgentLines;
use CaptainPbx\Modules\CaptainAi\Agent\AgentMail;
use CaptainPbx\Modules\CaptainAi\Agent\AgentSessions;
use CaptainPbx\Modules\CaptainAi\Transcription\CallSideAudio;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;

final class CaptainAiProcessor
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiRedis $redis,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiPolicy $policy,
        private readonly TenantMediaPaths $paths,
        private readonly TranscriptDocument $transcripts,
        private readonly CaptainAiOwnerResolver $owners,
        private readonly CaptainAiUsageService $usage,
        private readonly Connection $db,
        private readonly AgentSessions $agentSessions,
        private readonly AgentMail $agentMail,
        private readonly CaptainAiUsageCheck $usageCheck,
        private readonly AgentJourney $journey,
        private readonly AgentLines $lines,
    ) {
    }

    /** @return array{processed: int, failed: int, empty: bool} */
    public function drain(int $limit = 25): array
    {
        $this->closeStale();
        $this->agentSessions->closeStale();
        $this->agentSessions->forgetOld();
        $this->agentSessions->addLineQuality();
        $this->agentSessions->explainFaults();
        $this->journey->follow();
        $this->agentMail->send();
        try {
            $this->usageCheck->vendorSetups();
            $this->lines->prepare();
            $this->usageCheck->run();
        } catch (\Throwable) {
            // Recording lines and comparing numbers must not hold up transcription.
        }
        $processed = 0;
        $failed = 0;
        $payloads = $this->redis->popJobs($limit);
        if ($payloads === []) {
            // Fallback: claim queued rows if Redis empty (restart / no Redis)
            $payloads = $this->claimFromDb($limit);
        }
        foreach ($payloads as $raw) {
            try {
                /** @var array<string, mixed> $job */
                $job = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if ($this->processOne($job)) {
                    $processed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                try {
                    /** @var array<string, mixed> $job */
                    $job = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    $this->failJob($job, $e->getMessage());
                } catch (\Throwable) {
                }
            }
        }

        return ['processed' => $processed, 'failed' => $failed, 'empty' => $payloads === []];
    }

    /** @param array<string, mixed> $job */
    private function processOne(array $job): bool
    {
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $jobId = (string) ($job['job_id'] ?? '');
        $sourceType = (string) ($job['source_type'] ?? '');
        $sourceId = (string) ($job['source_id'] ?? '');
        $locator = (string) ($job['audio_locator'] ?? '');
        $kind = (string) ($job['kind'] ?? 'call');
        $ownerUserId = isset($job['owner_user_id']) ? (string) $job['owner_user_id'] : null;
        $ctx = TenantContext::forTenant($tenantId);
        // The same job can arrive from Redis and from the table. Only one worker may take it.
        $claimed = $this->db->execute(
            "UPDATE captainai_jobs SET status = 'processing', started_at = ?, attempts = attempts + 1 WHERE id = ? AND tenant_id = ? AND status = 'queued'",
            [gmdate('c'), $jobId, $tenantId],
        )->rowCount();
        if ($claimed !== 1) {
            return false;
        }
        $attempt = (int) ($this->factory->tenant('captainai_jobs', $ctx)->find($jobId)['attempts'] ?? 1);
        $audioPath = $this->resolveAudioPath($tenantId, $locator);
        $vendorRow = null;
        if (!empty($job['vendor_id'])) {
            $vendorRow = $this->factory->system('captainai_vendors')->find((string) $job['vendor_id']);
        }
        $vendorRow ??= $this->vendors->defaultRow();
        if ($vendorRow === null) {
            throw new \RuntimeException('No AI vendor configured');
        }
        $driver = $this->vendors->driverForRow($vendorRow);
        $settings = $this->policy->tenantSettings($tenantId);
        $transcribePath = $audioPath;
        $stereo = null;
        if ($this->isCallRecording($sourceType)) {
            $stereo = CallSideAudio::stereoBeside($audioPath);
            if ($stereo !== null) {
                $transcribePath = $stereo;
            }
        }
        try {
            $result = $driver->transcribe($transcribePath, [
                'model' => (string) ($vendorRow['model'] ?? '') ?: $this->vendors->defaultModel((string) ($vendorRow['driver'] ?? '')),
                'language' => $settings['language'] !== '' ? $settings['language'] : (string) ($vendorRow['language'] ?? 'en'),
                'diarize' => $stereo === null && $settings['diarize'],
                'multichannel' => $stereo !== null,
                'sentiment' => $settings['sentiment_enabled'],
            ]);
        } finally {
            if ($stereo !== null && is_file($stereo)) {
                @unlink($stereo);
            }
        }
        $ok = !empty($result['success']);
        $usage = $ok || !empty($result['maybe_billed']) ? max(0, (int) ($result['usage_seconds'] ?? 0)) : 0;
        // Saved before anything else can fail: the vendor has already done the work.
        $this->usage->record($tenantId, [
            'request_key' => 'stt:' . $jobId . ':' . $attempt,
            'feature' => 'transcription',
            'unit' => 'seconds',
            'quantity' => $usage,
            'cap_seconds' => $usage,
            'estimated' => !$ok && $usage > 0,
            'result' => $ok ? 'success' : ($usage > 0 ? 'unknown' : 'failed'),
            'vendor' => (string) ($vendorRow['driver'] ?? ''),
            'model' => (string) ($vendorRow['model'] ?? ''),
            'vendor_request_id' => $result['request_id'] ?? null,
            'source_module' => $kind === 'voicemail' ? 'voicemail' : 'recordings',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'linkedid' => $sourceType === 'call_recording' ? $sourceId : null,
            'user_id' => $ownerUserId,
        ]);
        if (!$ok) {
            throw new \RuntimeException((string) ($result['error'] ?? 'transcription failed'));
        }

        $parties = $this->owners->parties($tenantId, $sourceType, $sourceId);
        $meta = [
            'kind' => $kind,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'linkedid' => $sourceType === 'call_recording' ? $sourceId : null,
            'owner_user_id' => $ownerUserId,
            'tenant_id' => $tenantId,
            'provider' => (string) ($vendorRow['driver'] ?? ''),
            'sentiment_overall' => $result['sentiment_overall'] ?? null,
            'summary' => isset($result['summary']) && is_string($result['summary']) && $result['summary'] !== ''
                ? $result['summary']
                : null,
            'src' => $parties['a']['number'] !== '' ? $parties['a']['number'] : null,
            'src_name' => $parties['a']['name'] !== '' ? $parties['a']['name'] : null,
            'dst' => $parties['b']['number'] !== '' ? $parties['b']['number'] : null,
            'dst_name' => $parties['b']['name'] !== '' ? $parties['b']['name'] : null,
        ];
        $doc = $this->transcripts->build($meta, $result['utterances'] ?? [], $locator);
        $uuid = (string) $doc['uuid'];
        $dir = $this->paths->ensureDir($this->paths->tenantRoot($tenantId) . '/captainai/transcript');
        $transcriptPath = $dir . '/' . $uuid . '.json';
        file_put_contents($transcriptPath, json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        if (is_array($result['raw'] ?? null)) {
            file_put_contents(
                $dir . '/' . $uuid . '.' . self::sidecarDriver((string) ($vendorRow['driver'] ?? '')) . '.json',
                json_encode($result['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            );
        }

        $convId = Ulid::generate();
        $this->factory->tenant('captainai_conversations', $ctx)->insert([
            'id' => $convId,
            'uuid' => $uuid,
            'kind' => $kind === 'voicemail' ? 'voicemail' : 'call',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'owner_user_id' => $ownerUserId,
            'linkedid' => $meta['linkedid'],
            'sentiment_overall' => $meta['sentiment_overall'],
            'status' => 'complete',
            'usage_seconds' => $usage,
            'provider' => (string) ($vendorRow['driver'] ?? ''),
            'transcript_path' => $transcriptPath,
        ]);
        if ($jobId !== '') {
            $this->factory->tenant('captainai_jobs', $ctx)->update($jobId, [
                'status' => 'complete',
                'usage_seconds' => $usage,
                'finished_at' => gmdate('c'),
                'error' => null,
            ]);
        }
        $this->markSource($ctx, $sourceType, $sourceId, 'ready', $convId);

        return true;
    }

    /** @param array<string, mixed> $job */
    private function failJob(array $job, string $error): void
    {
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $jobId = (string) ($job['job_id'] ?? '');
        if ($tenantId === '') {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        if ($jobId !== '') {
            $this->factory->tenant('captainai_jobs', $ctx)->update($jobId, [
                'status' => 'failed',
                'error' => substr($error, 0, 2000),
                'finished_at' => gmdate('c'),
            ]);
        }
        $this->markSource(
            $ctx,
            (string) ($job['source_type'] ?? ''),
            (string) ($job['source_id'] ?? ''),
            'failed',
            null,
        );
    }

    /**
     * Prefer the absolute file the owning module stored.
     * Voicemail jobs have also been queued with `{extension}/messages/{id}.wav`.
     * That relative form lives under the tenant voicemail directory.
     */
    private function isCallRecording(string $sourceType): bool
    {
        return in_array($sourceType, ['call_recording', 'recording', 'call'], true);
    }

    private function resolveAudioPath(string $tenantId, string $locator): string
    {
        if ($locator !== '' && str_starts_with($locator, '/') && is_file($locator)) {
            return $locator;
        }
        $rel = ltrim(str_replace(["\0", '..'], '', $locator), '/');
        if ($tenantId !== '' && $rel !== '') {
            $root = $this->paths->tenantRoot($tenantId);
            foreach (['/voicemail/', '/recordings/'] as $dir) {
                $candidate = $root . $dir . $rel;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        throw new \RuntimeException('Audio not found: ' . $locator);
    }

    private function markSource(TenantContext $ctx, string $sourceType, string $sourceId, string $status, ?string $transcriptId): void
    {
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            foreach ($this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $sourceId]) as $row) {
                $patch = ['transcript_status' => $status];
                if ($transcriptId !== null) {
                    // column may not exist; ignore
                }
                $this->factory->tenant('recordings_items', $ctx)->update((string) $row['id'], $patch);
            }
        }
        if ($sourceType === 'voicemail') {
            try {
                $this->factory->tenant('vm_messages', $ctx)->update($sourceId, [
                    'transcript_status' => $status,
                ]);
            } catch (\Throwable) {
            }
            if ($transcriptId !== null && strlen($transcriptId) === 26) {
                try {
                    $this->factory->tenant('vm_messages', $ctx)->update($sourceId, [
                        'transcript_id' => $transcriptId,
                    ]);
                } catch (\Throwable) {
                }
            }
        }
    }

    /** A worker that died mid-request leaves its job running. Count the held minutes and close it. */
    /** Raw vendor JSON is kept as {uuid}.{driver}.json beside the transcript. */
    public static function sidecarDriver(string $driver): string
    {
        $clean = preg_replace('/[^a-z0-9]/', '', strtolower($driver));

        return is_string($clean) && $clean !== '' ? $clean : 'vendor';
    }

    private function closeStale(): void
    {
        $rows = $this->db->select(
            "SELECT * FROM captainai_jobs WHERE status = 'processing' AND started_at < ? LIMIT 100",
            [gmdate('c', time() - 7200)],
        );
        foreach ($rows as $job) {
            $seconds = (int) ($job['reserved_seconds'] ?? 60);
            $vendor = !empty($job['vendor_id']) ? $this->factory->system('captainai_vendors')->find((string) $job['vendor_id']) : null;
            $this->usage->record((string) $job['tenant_id'], [
                'request_key' => 'stt:' . $job['id'] . ':' . (int) $job['attempts'],
                'feature' => 'transcription',
                'unit' => 'seconds',
                'quantity' => $seconds,
                'cap_seconds' => $seconds,
                'estimated' => true,
                'result' => 'unknown',
                'vendor' => (string) ($vendor['driver'] ?? ''),
                'model' => (string) ($vendor['model'] ?? ''),
                'source_module' => ($job['kind'] ?? '') === 'voicemail' ? 'voicemail' : 'recordings',
                'source_type' => (string) $job['source_type'],
                'source_id' => (string) $job['source_id'],
                'user_id' => $job['owner_user_id'] ?? null,
            ]);
            $this->failJob([
                'tenant_id' => (string) $job['tenant_id'],
                'job_id' => (string) $job['id'],
                'source_type' => (string) $job['source_type'],
                'source_id' => (string) $job['source_id'],
            ], 'The worker stopped before it finished');
        }
    }

    /** @return list<string> */
    private function claimFromDb(int $limit): array
    {
        $out = [];
        foreach ($this->factory->global('tenants_tenants')->all() as $t) {
            if (($t['status'] ?? '') === 'disabled') {
                continue;
            }
            $tid = (string) $t['id'];
            $ctx = TenantContext::forTenant($tid);
            foreach ($this->factory->tenant('captainai_jobs', $ctx)->filter([['status', '=', 'queued']], 'id', 'ASC', $limit) as $job) {
                $out[] = json_encode([
                    'job_id' => (string) $job['id'],
                    'tenant_id' => $tid,
                    'source_type' => (string) ($job['source_type'] ?? ''),
                    'source_id' => (string) ($job['source_id'] ?? ''),
                    'owner_user_id' => $job['owner_user_id'] ?? null,
                    'audio_locator' => (string) ($job['audio_locator'] ?? ''),
                    'kind' => str_starts_with((string) ($job['source_type'] ?? ''), 'voice') ? 'voicemail' : 'call',
                    'vendor_id' => $job['vendor_id'] ?? null,
                ], JSON_THROW_ON_ERROR);
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }
}
