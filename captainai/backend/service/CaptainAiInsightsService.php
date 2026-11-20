<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class CaptainAiInsightsService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiPolicy $policy,
        private readonly CaptainAiRedis $redis,
        private readonly CurrentTenant $current,
        private readonly CaptainAiTenantService $tenant,
        private readonly CaptainAiOwnerResolver $owners,
    ) {
    }

    /**
     * Templates are pre-configured filter presets for the Activity landing.
     *
     * @return list<array{id: string, label: string, description: string, filters: array{kind?: string, sentiment?: string, status?: string}}>
     */
    public function templates(): array
    {
        return [
            [
                'id' => 'all',
                'label' => 'All activity',
                'description' => 'Every call and voicemail with Transcription',
                'filters' => [],
            ],
            [
                'id' => 'calls',
                'label' => 'Call recordings',
                'description' => 'Only call recording transcriptions',
                'filters' => ['kind' => 'call'],
            ],
            [
                'id' => 'voicemail',
                'label' => 'Voicemail',
                'description' => 'Only voicemail transcriptions',
                'filters' => ['kind' => 'voicemail'],
            ],
            [
                'id' => 'negative',
                'label' => 'Negative sentiment',
                'description' => 'Conversations tagged negative',
                'filters' => ['sentiment' => 'negative'],
            ],
            [
                'id' => 'positive',
                'label' => 'Positive sentiment',
                'description' => 'Conversations tagged positive',
                'filters' => ['sentiment' => 'positive'],
            ],
            [
                'id' => 'neutral',
                'label' => 'Neutral',
                'description' => 'Conversations tagged neutral',
                'filters' => ['sentiment' => 'neutral'],
            ],
            [
                'id' => 'failed',
                'label' => 'Failed / capped',
                'description' => 'Jobs that failed or hit the minute cap',
                'filters' => ['status' => 'failed'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $templateId, ?string $kind = null, ?string $sentiment = null, ?string $status = null): array
    {
        $tenantId = $this->requireEntitled();
        $ctx = TenantContext::forTenant($tenantId);
        $period = gmdate('Ym');
        $usage = $this->redis->usageSnapshot($tenantId, $period);
        $ent = $this->policy->entitlement($tenantId);
        $capSec = max(0, (int) ($ent['monthly_minute_cap'] ?? 0) * 60);

        $preset = $this->presetFilters($templateId);
        $kindFilter = $kind !== null && $kind !== '' ? $kind : ($preset['kind'] ?? null);
        $sentimentFilter = $sentiment !== null && $sentiment !== '' ? $sentiment : ($preset['sentiment'] ?? null);
        $statusFilter = $status !== null && $status !== '' ? $status : ($preset['status'] ?? null);

        // Charts always reflect the full month (unfiltered) so operators can click to filter.
        $all = $this->tenant->listConversations(null, null, 1000);
        $charts = $this->buildCharts($all);

        if ($statusFilter === 'failed') {
            $rows = $this->failedAsRows($ctx);
        } else {
            $rows = [];
            foreach ($all as $c) {
                if ($kindFilter !== null && (string) ($c['kind'] ?? '') !== $kindFilter) {
                    continue;
                }
                if ($sentimentFilter !== null && (string) ($c['sentiment_overall'] ?? '') !== $sentimentFilter) {
                    continue;
                }
                if ($statusFilter !== null && $statusFilter !== 'failed' && (string) ($c['status'] ?? '') !== $statusFilter) {
                    continue;
                }
                $rows[] = $this->enrichRow($ctx, $c);
            }
        }

        $kpis = [
            'usage_seconds' => max($usage['used'], $usage['reserved']),
            'cap_seconds' => $capSec,
            'completed' => count(array_filter($all, static fn (array $c): bool => ($c['status'] ?? '') === 'complete')),
            'total' => count($all),
            'filtered' => count($rows),
            'negative_pct' => $this->pct((int) ($charts['by_sentiment']['negative'] ?? 0), array_sum($charts['by_sentiment'])),
            'calls' => (int) ($charts['by_kind_count']['call'] ?? 0),
            'voicemail' => (int) ($charts['by_kind_count']['voicemail'] ?? 0),
        ];

        return [
            'template' => $templateId,
            'filters' => [
                'kind' => $kindFilter,
                'sentiment' => $sentimentFilter,
                'status' => $statusFilter,
            ],
            'kpis' => $kpis,
            'charts' => $charts,
            'rows' => $rows,
            'period' => $period,
        ];
    }

    private function requireEntitled(): string
    {
        $tenantId = $this->current->requireTenant()->tenantId();
        if (!$this->policy->tenantEntitled($tenantId)) {
            throw new AccessDeniedException('captainai.read');
        }

        return $tenantId;
    }

    /** @return array{kind?: string, sentiment?: string, status?: string} */
    private function presetFilters(string $templateId): array
    {
        foreach ($this->templates() as $tpl) {
            if ($tpl['id'] === $templateId) {
                return $tpl['filters'];
            }
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $conversations
     * @return array<string, mixed>
     */
    private function buildCharts(array $conversations): array
    {
        $byKindCount = ['call' => 0, 'voicemail' => 0];
        $byKindSeconds = ['call' => 0, 'voicemail' => 0];
        $bySentiment = ['positive' => 0, 'negative' => 0, 'neutral' => 0, 'unknown' => 0];
        foreach ($conversations as $c) {
            $k = (string) ($c['kind'] ?? 'call');
            if (!isset($byKindCount[$k])) {
                $k = 'call';
            }
            $byKindCount[$k]++;
            $byKindSeconds[$k] = ($byKindSeconds[$k] ?? 0) + (int) ($c['usage_seconds'] ?? 0);
            $s = (string) ($c['sentiment_overall'] ?? 'unknown');
            if (!isset($bySentiment[$s])) {
                $s = 'unknown';
            }
            $bySentiment[$s]++;
        }

        return [
            'by_kind_count' => $byKindCount,
            'by_kind_seconds' => $byKindSeconds,
            'by_sentiment' => $bySentiment,
        ];
    }

    /**
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private function enrichRow(TenantContext $ctx, array $c): array
    {
        $id = (string) ($c['id'] ?? '');
        $full = $id !== '' ? $this->factory->tenant('captainai_conversations', $ctx)->find($id) : null;
        $transcriptPath = (string) ($full['transcript_path'] ?? '');
        $hasTranscript = $transcriptPath !== '' && is_file($transcriptPath);
        $preview = '';
        if ($hasTranscript) {
            $preview = $this->transcriptPreview($transcriptPath);
        }
        $ownerId = (string) ($c['owner_user_id'] ?? '');
        $person = '';
        if ($ownerId !== '') {
            $profile = $this->factory->global('users_profiles')->find($ownerId);
            $person = (string) ($profile['display_name'] ?? $ownerId);
        }
        $sourceType = (string) ($c['source_type'] ?? '');
        $sourceId = (string) ($c['source_id'] ?? '');
        $parties = $this->owners->parties($ctx->tenantId(), $sourceType, $sourceId);

        return [
            'id' => $id,
            'uuid' => (string) ($c['uuid'] ?? ''),
            'kind' => (string) ($c['kind'] ?? ''),
            'source_type' => (string) ($c['source_type'] ?? ''),
            'source_id' => (string) ($c['source_id'] ?? ''),
            'owner_user_id' => $c['owner_user_id'] ?? null,
            'person' => $person,
            'party_a' => $parties['a'],
            'party_b' => $parties['b'],
            'audio_url' => $this->audioUrl($sourceType, $sourceId),
            'linkedid' => $c['linkedid'] ?? null,
            'sentiment_overall' => $c['sentiment_overall'] ?? null,
            'status' => (string) ($c['status'] ?? ''),
            'usage_seconds' => (int) ($c['usage_seconds'] ?? 0),
            'provider' => (string) ($c['provider'] ?? ''),
            'created_at' => $c['created_at'] ?? null,
            'has_transcript' => $hasTranscript,
            'transcript_preview' => $preview,
        ];
    }

    private function transcriptPreview(string $transcriptPath): string
    {
        try {
            $raw = json_decode((string) file_get_contents($transcriptPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return '';
        }
        if (!is_array($raw) || !isset($raw['dialog']) || !is_array($raw['dialog'])) {
            return '';
        }
        $parts = [];
        foreach ($raw['dialog'] as $d) {
            if (!is_array($d)) {
                continue;
            }
            $body = trim((string) ($d['body'] ?? ''));
            if ($body !== '') {
                $parts[] = $body;
            }
            if (count($parts) >= 3) {
                break;
            }
        }
        $text = implode(' ', $parts);
        if (strlen($text) > 160) {
            return substr($text, 0, 157) . '…';
        }

        return $text;
    }

    /** @return list<array<string, mixed>> */
    private function failedAsRows(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant('captainai_jobs', $ctx)->all() as $job) {
            if (!in_array((string) ($job['status'] ?? ''), ['failed', 'capped'], true)) {
                continue;
            }
            $sourceType = (string) ($job['source_type'] ?? '');
            $sourceId = (string) ($job['source_id'] ?? '');
            $parties = $this->owners->parties($ctx->tenantId(), $sourceType, $sourceId);
            $out[] = [
                'id' => (string) $job['id'],
                'uuid' => '',
                'kind' => str_contains($sourceType, 'voicemail') ? 'voicemail' : 'call',
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'owner_user_id' => $job['owner_user_id'] ?? null,
                'person' => '',
                'party_a' => $parties['a'],
                'party_b' => $parties['b'],
                'audio_url' => $this->audioUrl($sourceType, $sourceId),
                'linkedid' => null,
                'sentiment_overall' => null,
                'status' => (string) ($job['status'] ?? ''),
                'usage_seconds' => (int) ($job['usage_seconds'] ?? 0),
                'provider' => '',
                'created_at' => $job['finished_at'] ?? $job['created_at'] ?? null,
                'has_transcript' => false,
                'transcript_preview' => (string) ($job['error'] ?? ''),
                'error' => (string) ($job['error'] ?? ''),
            ];
        }

        return $out;
    }

    private function audioUrl(string $sourceType, string $sourceId): ?string
    {
        if ($sourceId === '') {
            return null;
        }
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            return '/api/v1/recordings/' . rawurlencode($sourceId);
        }
        if ($sourceType === 'voicemail' || str_contains($sourceType, 'voicemail')) {
            return '/api/v1/voicemail/messages/' . rawurlencode($sourceId) . '/audio';
        }

        return null;
    }

    private function pct(int $part, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return round(100 * $part / $total, 1);
    }
}
