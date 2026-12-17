<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Media\TranscriptionRequest;
use CaptainPbx\CaptainCore\Media\TranscriptLookup;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;

/**
 * Core port implementer - hot-path enqueue only; workers do STT.
 */
final class CaptainAiTranscription implements TranscriptionRequest, TranscriptLookup
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiPolicy $policy,
        private readonly CaptainAiRedis $redis,
        private readonly CaptainAiVendorService $vendors,
        private readonly CaptainAiOwnerResolver $owners,
        private readonly TranscriptDocument $transcripts,
        private readonly CaptainAiUsageService $usage,
    ) {
    }

    public function supported(): bool
    {
        return $this->vendors->defaultRow() !== null;
    }

    public function enqueue(string $tenantId, string $sourceType, string $sourceId, string $audioLocator): void
    {
        $kind = $this->kindFromSource($sourceType);
        $ownerUserId = $this->owners->resolve($tenantId, $sourceType, $sourceId);
        if (!$this->policy->allows($tenantId, $kind, $ownerUserId, $sourceId)) {
            return;
        }
        $estimate = self::estimateSeconds($audioLocator);
        $ctx = TenantContext::forTenant($tenantId);
        $jobs = $this->factory->tenant('captainai_jobs', $ctx);
        if ($jobs->count([['source_type', '=', $sourceType], ['source_id', '=', $sourceId], ['status', 'IN', ['queued', 'processing']]]) > 0) {
            return;
        }
        $vendor = $this->vendors->defaultRow();
        $jobId = Ulid::generate();
        try {
            $reserved = $this->usage->reserve($tenantId, 'transcription', $estimate, static function () use ($jobs, $jobId, $sourceType, $sourceId, $ownerUserId, $audioLocator, $vendor, $estimate, $kind): void {
                $jobs->insert([
                    'id' => $jobId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'owner_user_id' => $ownerUserId,
                    'audio_locator' => $audioLocator,
                    'status' => 'queued',
                    'attempts' => 0,
                    'vendor_id' => $vendor['id'] ?? null,
                    'usage_seconds' => 0,
                    'reserved_seconds' => $estimate,
                    'kind' => substr($kind, 0, 16),
                ]);
            });
        } catch (\Throwable) {
            // Usage unknown: do not spend, and never break the recording that asked.
            $reserved = false;
        }
        if (!$reserved) {
            $this->markSource($tenantId, $sourceType, $sourceId, 'capped');
            try {
                $this->usage->record($tenantId, [
                    'request_key' => 'capped:' . gmdate('Ym') . ':' . $sourceType . ':' . $sourceId,
                    'feature' => 'transcription',
                    'unit' => 'seconds',
                    'quantity' => 0,
                    'result' => 'capped',
                    'vendor' => (string) ($vendor['driver'] ?? ''),
                    'model' => (string) ($vendor['model'] ?? ''),
                    'source_module' => $kind === 'voicemail' ? 'voicemail' : 'recordings',
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'user_id' => $ownerUserId,
                ]);
            } catch (\Throwable) {
            }

            return;
        }
        $this->redis->pushJob(json_encode([
            'job_id' => $jobId,
            'tenant_id' => $tenantId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'owner_user_id' => $ownerUserId,
            'audio_locator' => $audioLocator,
            'kind' => $kind,
            'vendor_id' => $vendor['id'] ?? null,
        ], JSON_THROW_ON_ERROR));
        $this->markSource($tenantId, $sourceType, $sourceId, 'pending');
    }

    /** Seconds in an 8 kHz 16-bit WAV; one minute when the size is not known. */
    private static function estimateSeconds(string $path): int
    {
        if (str_starts_with($path, '/') && str_ends_with(strtolower($path), '.wav') && is_file($path)) {
            return max(1, (int) ceil((int) filesize($path) / 16000));
        }

        return 60;
    }

    public function get(string $tenantId, string $sourceType, string $sourceId): ?array
    {
        $ctx = TenantContext::forTenant($tenantId);
        foreach ($this->factory->tenant('captainai_conversations', $ctx)->all() as $row) {
            if ((string) ($row['source_type'] ?? '') === $sourceType
                && (string) ($row['source_id'] ?? '') === $sourceId) {
                $text = null;
                $utterances = [];
                $summary = '';
                $path = (string) ($row['transcript_path'] ?? '');
                if ($path !== '' && is_file($path)) {
                    try {
                        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                        if (is_array($decoded)) {
                            $doc = $this->transcripts->ensureTranscript($this->transcripts->overlayParties(
                                $decoded,
                                $this->owners->parties($tenantId, $sourceType, $sourceId),
                            ));
                            $full = trim((string) ($doc['transcript'] ?? ''));
                            $text = $full !== '' ? $full : null;
                            $utterances = is_array($doc['utterances'] ?? null) ? $doc['utterances'] : [];
                            $summary = trim((string) ($doc['summary'] ?? ''));
                        }
                    } catch (\Throwable) {
                        $text = null;
                    }
                }

                return [
                    'status' => (string) ($row['status'] ?? 'unknown'),
                    'text' => $text,
                    'utterances' => $utterances,
                    'sentiment_overall' => $row['sentiment_overall'] ?? null,
                    'summary' => ($summary ?? '') !== '' ? $summary : null,
                    'transcript_id' => (string) ($row['uuid'] ?? $row['id'] ?? ''),
                    'usage_seconds' => (int) ($row['usage_seconds'] ?? 0),
                ];
            }
        }
        foreach ($this->factory->tenant('captainai_jobs', $ctx)->all() as $job) {
            if ((string) ($job['source_type'] ?? '') === $sourceType
                && (string) ($job['source_id'] ?? '') === $sourceId) {
                return [
                    'status' => (string) ($job['status'] ?? 'queued'),
                    'text' => null,
                    'utterances' => [],
                    'sentiment_overall' => null,
                    'summary' => null,
                    'transcript_id' => null,
                    'usage_seconds' => (int) ($job['usage_seconds'] ?? 0),
                ];
            }
        }

        return null;
    }

    private function kindFromSource(string $sourceType): string
    {
        return match ($sourceType) {
            'voicemail', 'vm' => 'voicemail',
            default => 'call',
        };
    }

    private function markSource(string $tenantId, string $sourceType, string $sourceId, string $status): void
    {
        $ctx = TenantContext::forTenant($tenantId);
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            foreach ($this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $sourceId]) as $row) {
                $this->factory->tenant('recordings_items', $ctx)->update((string) $row['id'], [
                    'transcript_status' => $status,
                ]);
            }
        }
        if ($sourceType === 'voicemail') {
            try {
                $msg = $this->factory->tenant('vm_messages', $ctx)->find($sourceId);
                if ($msg !== null) {
                    $this->factory->tenant('vm_messages', $ctx)->update($sourceId, [
                        'transcript_status' => $status,
                    ]);
                }
            } catch (\Throwable) {
            }
        }
    }
}
