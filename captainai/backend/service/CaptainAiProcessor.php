<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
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
    ) {
    }

    /** @return array{processed: int, failed: int, empty: bool} */
    public function drain(int $limit = 25): array
    {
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
                $this->processOne($job);
                $processed++;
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
    private function processOne(array $job): void
    {
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $jobId = (string) ($job['job_id'] ?? '');
        $sourceType = (string) ($job['source_type'] ?? '');
        $sourceId = (string) ($job['source_id'] ?? '');
        $locator = (string) ($job['audio_locator'] ?? '');
        $kind = (string) ($job['kind'] ?? 'call');
        $ownerUserId = isset($job['owner_user_id']) ? (string) $job['owner_user_id'] : null;
        $reserved = (int) ($job['reserved'] ?? 60);
        $ctx = TenantContext::forTenant($tenantId);
        if ($jobId !== '') {
            $this->factory->tenant('captainai_jobs', $ctx)->update($jobId, [
                'status' => 'processing',
                'started_at' => gmdate('c'),
                'attempts' => ((int) (($this->factory->tenant('captainai_jobs', $ctx)->find($jobId)['attempts'] ?? 0)) + 1),
            ]);
        }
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
                'model' => (string) ($vendorRow['model'] ?? 'nova-3'),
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
        $usage = (int) ($result['usage_seconds'] ?? $reserved);
        $period = gmdate('Ym');
        $this->redis->incrUsage($tenantId, $period, 'reserved', -$reserved);
        $this->redis->incrUsage($tenantId, $period, 'used', $usage);
        if ($ownerUserId) {
            $this->redis->incrUserUsage($tenantId, $period, $ownerUserId, $kind, $usage);
        }

        if (empty($result['success'])) {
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
            'provider' => (string) ($vendorRow['driver'] ?? 'deepgram'),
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
                $dir . '/' . $uuid . '.deepgram.json',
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
        $this->flushUsageHints($tenantId, $period, $ownerUserId, $kind, $usage);
    }

    /** @param array<string, mixed> $job */
    private function failJob(array $job, string $error): void
    {
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $jobId = (string) ($job['job_id'] ?? '');
        $reserved = (int) ($job['reserved'] ?? 0);
        if ($tenantId === '') {
            return;
        }
        $period = gmdate('Ym');
        if ($reserved > 0) {
            $this->redis->incrUsage($tenantId, $period, 'reserved', -$reserved);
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

    private function flushUsageHints(string $tenantId, string $period, ?string $userId, string $kind, int $usage): void
    {
        $ctx = TenantContext::forTenant($tenantId);
        $found = null;
        foreach ($this->factory->tenant('captainai_usage_ledger', $ctx)->all() as $row) {
            if ((string) ($row['period'] ?? '') === $period) {
                $found = $row;
                break;
            }
        }
        if ($found === null) {
            $this->factory->tenant('captainai_usage_ledger', $ctx)->insert([
                'id' => Ulid::generate(),
                'period' => $period,
                'seconds_used' => $usage,
                'seconds_reserved' => 0,
            ]);
        } else {
            $this->factory->tenant('captainai_usage_ledger', $ctx)->update((string) $found['id'], [
                'seconds_used' => (int) ($found['seconds_used'] ?? 0) + $usage,
            ]);
        }
        if ($userId === null || $userId === '') {
            return;
        }
        $uFound = null;
        foreach ($this->factory->tenant('captainai_usage_by_user', $ctx)->all() as $row) {
            if ((string) ($row['period'] ?? '') === $period
                && (string) ($row['user_id'] ?? '') === $userId
                && (string) ($row['kind'] ?? '') === $kind) {
                $uFound = $row;
                break;
            }
        }
        if ($uFound === null) {
            $this->factory->tenant('captainai_usage_by_user', $ctx)->insert([
                'id' => Ulid::generate(),
                'period' => $period,
                'user_id' => $userId,
                'kind' => $kind,
                'seconds_used' => $usage,
                'job_count' => 1,
            ]);
        } else {
            $this->factory->tenant('captainai_usage_by_user', $ctx)->update((string) $uFound['id'], [
                'seconds_used' => (int) ($uFound['seconds_used'] ?? 0) + $usage,
                'job_count' => (int) ($uFound['job_count'] ?? 0) + 1,
            ]);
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
            foreach ($this->factory->tenant('captainai_jobs', $ctx)->all() as $job) {
                if ((string) ($job['status'] ?? '') !== 'queued') {
                    continue;
                }
                $out[] = json_encode([
                    'job_id' => (string) $job['id'],
                    'tenant_id' => $tid,
                    'source_type' => (string) ($job['source_type'] ?? ''),
                    'source_id' => (string) ($job['source_id'] ?? ''),
                    'owner_user_id' => $job['owner_user_id'] ?? null,
                    'audio_locator' => (string) ($job['audio_locator'] ?? ''),
                    'kind' => str_starts_with((string) ($job['source_type'] ?? ''), 'voice') ? 'voicemail' : 'call',
                    'vendor_id' => $job['vendor_id'] ?? null,
                    'reserved' => 60,
                ], JSON_THROW_ON_ERROR);
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }
}
