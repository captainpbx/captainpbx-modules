<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptDocument;
use CaptainPbx\Modules\CaptainAi\Transcript\TranscriptPdf;
use RuntimeException;

final class CaptainAiTenantService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CaptainAiPolicy $policy,
        private readonly CurrentTenant $current,
        private readonly CaptainAiUsageService $usage,
        private readonly CaptainAiOwnerResolver $owners,
        private readonly TranscriptDocument $transcripts,
        private readonly TenantMediaPaths $paths,
        private readonly TranscriptPdf $pdf,
    ) {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $tenantId = $this->requireEntitledTenant();
        $settings = $this->policy->tenantSettings($tenantId);
        $ent = $this->policy->entitlement($tenantId);
        $period = gmdate('Ym');

        return [
            'entitled' => true,
            'settings' => $settings,
            'cap_minutes' => (int) ($ent['monthly_minute_cap'] ?? 0),
            'hard_cap' => (bool) ($ent['hard_cap'] ?? true),
            'usage_seconds' => $this->usage->usedSeconds($tenantId),
            'used' => $this->usage->usedByFeature($tenantId),
            'reserved_seconds' => $this->usage->reservedSeconds($tenantId),
            'period' => $period,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveSettings(array $payload): array
    {
        $tenantId = $this->requireEntitledTenant();
        $ctx = TenantContext::forTenant($tenantId);
        $inbound = !empty($payload['call_inbound']);
        $outbound = !empty($payload['call_outbound']);
        $internal = !empty($payload['call_internal']);
        $external = !empty($payload['call_external']);
        $fields = [
            'call_inbound' => $inbound ? 1 : 0,
            'call_outbound' => $outbound ? 1 : 0,
            'call_internal' => $internal ? 1 : 0,
            'call_external' => $external ? 1 : 0,
            // Legacy master: on if any call direction is enabled.
            'call_recordings' => ($inbound || $outbound || $internal || $external) ? 1 : 0,
            'voicemail' => !empty($payload['voicemail']) ? 1 : 0,
            'portal_transcripts' => !isset($payload['portal_transcripts']) || !empty($payload['portal_transcripts']) ? 1 : 0,
            'language' => trim((string) ($payload['language'] ?? '')),
            'diarize' => 1,
            'sentiment_enabled' => 1,
        ];
        $rows = $this->factory->tenant('captainai_tenant_settings', $ctx)->all();
        if ($rows === []) {
            $this->factory->tenant('captainai_tenant_settings', $ctx)->insert([
                'id' => Ulid::generate(),
                ...$fields,
            ]);
        } else {
            $this->factory->tenant('captainai_tenant_settings', $ctx)->update((string) $rows[0]['id'], $fields);
        }
        $this->policy->invalidateTenant($tenantId);

        return $this->status();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPeople(): array
    {
        return $this->allPeopleRows($this->requireEntitledTenant());
    }

    /**
     * Paginated people list for large tenants (filter + page server-side).
     *
     * @return array{
     *   people: list<array<string, mixed>>,
     *   total: int,
     *   matched: int,
     *   enabled: int,
     *   page: int,
     *   per_page: int,
     *   pages: int
     * }
     */
    public function listPeoplePage(string $q = '', string $view = 'all', int $page = 1, int $perPage = 50): array
    {
        $tenantId = $this->requireEntitledTenant();
        $perPage = max(10, min(200, $perPage));
        $page = max(1, $page);
        $view = in_array($view, ['all', 'on', 'off'], true) ? $view : 'all';
        $all = $this->allPeopleRows($tenantId);
        $enabled = 0;
        foreach ($all as $p) {
            if ($this->personEnabledCount($p) > 0) {
                $enabled++;
            }
        }
        $filtered = $this->filterPeople($all, $q, $view);
        $matched = count($filtered);
        $pages = max(1, (int) ceil($matched / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        return [
            'people' => array_values(array_slice($filtered, $offset, $perPage)),
            'total' => count($all),
            'matched' => $matched,
            'enabled' => $enabled,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function savePerson(string $userId, array $payload): array
    {
        $tenantId = $this->requireEntitledTenant();
        $this->upsertPersonPolicy($tenantId, $userId, $payload);

        return $this->personRow($tenantId, $userId);
    }

    /**
     * Bulk apply policy flags (selected ids, all matching filters, or entire tenant).
     *
     * @param array<string, mixed> $payload
     * @return array{updated: int}
     */
    public function bulkPeople(array $payload): array
    {
        $tenantId = $this->requireEntitledTenant();
        $applyAll = !empty($payload['apply_all']);
        $applyMatching = !empty($payload['apply_matching']);
        $ids = [];
        if ($applyAll) {
            foreach ($this->allPeopleRows($tenantId) as $p) {
                $ids[] = (string) $p['user_id'];
            }
        } elseif ($applyMatching) {
            $q = trim((string) ($payload['q'] ?? ''));
            $view = (string) ($payload['view'] ?? 'all');
            foreach ($this->filterPeople($this->allPeopleRows($tenantId), $q, $view) as $p) {
                $ids[] = (string) $p['user_id'];
            }
        } else {
            $raw = $payload['user_ids'] ?? [];
            if (!is_array($raw) || $raw === []) {
                throw new RuntimeException('Select at least one person, or apply to matching / all');
            }
            foreach ($raw as $id) {
                $id = (string) $id;
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
            $ids = array_keys($ids);
        }
        if ($ids === []) {
            throw new RuntimeException('No people match this selection');
        }
        $patch = is_array($payload['patch'] ?? null) ? $payload['patch'] : [];
        $policies = $this->policy->userPoliciesMap($tenantId);
        $updated = 0;
        foreach ($ids as $uid) {
            $current = $policies[$uid] ?? CaptainAiPolicy::defaultUserPolicy();
            $merged = $current;
            foreach (['call_inbound', 'call_outbound', 'call_internal', 'call_external', 'voicemail'] as $key) {
                if (array_key_exists($key, $patch)) {
                    $merged[$key] = !empty($patch[$key]);
                }
            }
            $this->upsertPersonPolicy($tenantId, $uid, $merged);
            $updated++;
        }

        return ['updated' => $updated];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allPeopleRows(string $tenantId): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $policies = $this->policy->userPoliciesMap($tenantId);
        $out = [];
        foreach ($this->factory->tenant('users_user_tenants', $ctx)->all() as $m) {
            $uid = (string) ($m['user_id'] ?? '');
            if ($uid === '') {
                continue;
            }
            $profile = $this->factory->global('users_profiles')->find($uid);
            $login = '';
            $aid = (string) ($profile['auth_account_id'] ?? '');
            if ($aid !== '') {
                $acc = $this->factory->global('auth_accounts')->find($aid);
                $login = (string) ($acc['username'] ?? '');
            }
            $pol = $policies[$uid] ?? CaptainAiPolicy::defaultUserPolicy();
            $out[] = [
                'user_id' => $uid,
                'display_name' => (string) ($profile['display_name'] ?? ($login !== '' ? $login : $uid)),
                'login' => $login,
                ...$pol,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['display_name'], $b['display_name']));

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function personRow(string $tenantId, string $userId): array
    {
        $profile = $this->factory->global('users_profiles')->find($userId);
        $login = '';
        $aid = (string) ($profile['auth_account_id'] ?? '');
        if ($aid !== '') {
            $acc = $this->factory->global('auth_accounts')->find($aid);
            $login = (string) ($acc['username'] ?? '');
        }
        $pol = $this->policy->userPolicy($tenantId, $userId);

        return [
            'user_id' => $userId,
            'display_name' => (string) ($profile['display_name'] ?? ($login !== '' ? $login : $userId)),
            'login' => $login,
            ...$pol,
        ];
    }

    /**
     * @param list<array<string, mixed>> $people
     * @return list<array<string, mixed>>
     */
    private function filterPeople(array $people, string $q, string $view): array
    {
        $needle = strtolower(trim($q));
        $view = in_array($view, ['all', 'on', 'off'], true) ? $view : 'all';
        $out = [];
        foreach ($people as $p) {
            $n = $this->personEnabledCount($p);
            if ($view === 'on' && $n === 0) {
                continue;
            }
            if ($view === 'off' && $n > 0) {
                continue;
            }
            if ($needle !== '') {
                $name = strtolower((string) ($p['display_name'] ?? ''));
                $login = strtolower((string) ($p['login'] ?? ''));
                if (!str_contains($name, $needle) && !str_contains($login, $needle)) {
                    continue;
                }
            }
            $out[] = $p;
        }

        return $out;
    }

    /** @param array<string, mixed> $p */
    private function personEnabledCount(array $p): int
    {
        $n = 0;
        foreach (['call_inbound', 'call_outbound', 'call_internal', 'call_external', 'voicemail'] as $key) {
            if (!empty($p[$key])) {
                $n++;
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $payload */
    private function upsertPersonPolicy(string $tenantId, string $userId, array $payload): void
    {
        Ulid::assertValid($userId);
        $ctx = TenantContext::forTenant($tenantId);
        $fields = [
            'call_inbound' => !empty($payload['call_inbound']) ? 1 : 0,
            'call_outbound' => !empty($payload['call_outbound']) ? 1 : 0,
            'call_internal' => !empty($payload['call_internal']) ? 1 : 0,
            'call_external' => !empty($payload['call_external']) ? 1 : 0,
            'voicemail' => !empty($payload['voicemail']) ? 1 : 0,
            // Keep legacy columns coherent for older rows / reports.
            'transcribe_calls' => (
                !empty($payload['call_inbound'])
                || !empty($payload['call_outbound'])
                || !empty($payload['call_internal'])
                || !empty($payload['call_external'])
            ) ? 'on' : 'off',
            'transcribe_voicemail' => !empty($payload['voicemail']) ? 'on' : 'off',
        ];
        $existing = null;
        foreach ($this->factory->tenant('captainai_user_policies', $ctx)->all() as $p) {
            if ((string) ($p['user_id'] ?? '') === $userId) {
                $existing = $p;
                break;
            }
        }
        if ($existing === null) {
            $this->factory->tenant('captainai_user_policies', $ctx)->insert([
                'id' => Ulid::generate(),
                'user_id' => $userId,
                ...$fields,
            ]);
        } else {
            $this->factory->tenant('captainai_user_policies', $ctx)->update((string) $existing['id'], $fields);
        }
    }

    /** @return list<array<string, mixed>> */
    public function listConversations(?string $kind = null, ?string $sentiment = null, int $limit = 100): array
    {
        $tenantId = $this->requireEntitledTenant();
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('captainai_conversations', $ctx)->all();
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        $out = [];
        foreach ($rows as $row) {
            if ($kind !== null && $kind !== '' && (string) ($row['kind'] ?? '') !== $kind) {
                continue;
            }
            if ($sentiment !== null && $sentiment !== '' && (string) ($row['sentiment_overall'] ?? '') !== $sentiment) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'uuid' => (string) ($row['uuid'] ?? ''),
                'kind' => (string) ($row['kind'] ?? ''),
                'source_type' => (string) ($row['source_type'] ?? ''),
                'source_id' => (string) ($row['source_id'] ?? ''),
                'owner_user_id' => $row['owner_user_id'] ?? null,
                'linkedid' => $row['linkedid'] ?? null,
                'sentiment_overall' => $row['sentiment_overall'] ?? null,
                'status' => (string) ($row['status'] ?? ''),
                'usage_seconds' => (int) ($row['usage_seconds'] ?? 0),
                'provider' => (string) ($row['provider'] ?? ''),
                'created_at' => $row['created_at'] ?? null,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function conversationDetail(string $id): array
    {
        $tenantId = $this->requireEntitledTenant();
        $ctx = TenantContext::forTenant($tenantId);
        $row = $this->factory->tenant('captainai_conversations', $ctx)->find($id);
        if ($row === null) {
            throw new RuntimeException('Conversation not found');
        }
        $sourceType = (string) ($row['source_type'] ?? '');
        $sourceId = (string) ($row['source_id'] ?? '');
        $parties = $this->owners->parties($tenantId, $sourceType, $sourceId);
        $document = null;
        $path = (string) ($row['transcript_path'] ?? '');
        if ($path !== '' && is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                $document = $this->transcripts->ensureTranscript($this->transcripts->overlayParties($decoded, $parties));
            }
        }

        return [
            'conversation' => [
                'id' => (string) $row['id'],
                'uuid' => (string) ($row['uuid'] ?? ''),
                'kind' => (string) ($row['kind'] ?? ''),
                'sentiment_overall' => $row['sentiment_overall'] ?? null,
                'status' => (string) ($row['status'] ?? ''),
                'usage_seconds' => (int) ($row['usage_seconds'] ?? 0),
                'created_at' => $row['created_at'] ?? null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'linkedid' => $row['linkedid'] ?? null,
                'has_transcript' => $path !== '' && is_file($path),
                'party_a' => $parties['a'],
                'party_b' => $parties['b'],
                'audio_url' => $this->audioUrl($sourceType, $sourceId),
            ],
            'summary' => is_array($document) ? (string) ($document['summary'] ?? '') : '',
            'transcript' => is_array($document) ? (string) ($document['transcript'] ?? '') : '',
            'utterances' => is_array($document) && is_array($document['utterances'] ?? null) ? $document['utterances'] : [],
        ];
    }

    /** @return array{path: string, filename: string, json: string} */
    public function transcriptDownload(string $id): array
    {
        $tenantId = $this->requireEntitledTenant();
        $ctx = TenantContext::forTenant($tenantId);
        $row = $this->factory->tenant('captainai_conversations', $ctx)->find($id);
        if ($row === null) {
            throw new RuntimeException('Conversation not found');
        }
        $path = (string) ($row['transcript_path'] ?? '');
        if ($path === '' || !is_file($path)) {
            throw new RuntimeException('Transcript file is not available');
        }
        $uuid = (string) ($row['uuid'] ?? $id);
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Transcript file is not available');
        }
        $sourceType = (string) ($row['source_type'] ?? '');
        $sourceId = (string) ($row['source_id'] ?? '');
        $doc = $this->transcripts->ensureTranscript(
            $this->transcripts->overlayParties($decoded, $this->owners->parties($tenantId, $sourceType, $sourceId)),
        );
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Transcript file is not available');
        }

        return [
            'path' => $path,
            'filename' => 'captainai-' . $uuid . '.transcript.json',
            'json' => $json,
        ];
    }

    /** @return array{filename: string, bytes: string} */
    public function transcriptPdf(string $id): array
    {
        $detail = $this->conversationDetail($id);

        return [
            'filename' => 'transcript-' . $id . '.pdf',
            'bytes' => $this->pdf->render($detail),
        ];
    }

    /**
     * Remove Activity rows. The call recording and voicemail audio stay.
     *
     * @param list<mixed> $ids
     * @return array{deleted: int}
     */
    public function deleteActivity(array $ids): array
    {
        $tenantId = $this->requireEntitledTenant();
        $ctx = TenantContext::forTenant($tenantId);
        $deleted = 0;
        $seen = [];
        foreach (array_slice($ids, 0, 200) as $id) {
            if (!is_string($id) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $row = $this->factory->tenant('captainai_conversations', $ctx)->find($id);
            if ($row !== null) {
                $this->removeTranscript($tenantId, (string) ($row['transcript_path'] ?? ''));
                $this->factory->tenant('captainai_conversations', $ctx)->delete($id);
                $this->clearSource($ctx, (string) ($row['source_type'] ?? ''), (string) ($row['source_id'] ?? ''));
                $deleted++;
                continue;
            }
            $job = $this->factory->tenant('captainai_jobs', $ctx)->find($id);
            if ($job !== null) {
                $this->factory->tenant('captainai_jobs', $ctx)->delete($id);
                $deleted++;
            }
        }

        return ['deleted' => $deleted];
    }

    private function removeTranscript(string $tenantId, string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            return;
        }
        $real = realpath($path);
        $root = realpath($this->paths->tenantRoot($tenantId) . '/captainai/transcript');
        if ($real === false || $root === false || !is_file($real)) {
            return;
        }
        if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return;
        }
        @unlink($real);
        $base = substr($real, 0, -5);
        if (!str_ends_with($real, '.json') || preg_match('/\.[a-z0-9]+$/', basename($base)) === 1) {
            return;
        }
        foreach (glob($base . '.*.json') ?: [] as $sidecar) {
            if (preg_match('/\.[a-z0-9]+\.json$/', $sidecar) === 1 && is_file($sidecar)) {
                @unlink($sidecar);
            }
        }
    }

    private function clearSource(TenantContext $ctx, string $sourceType, string $sourceId): void
    {
        if ($sourceId === '') {
            return;
        }
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            foreach ($this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $sourceId]) as $row) {
                $this->factory->tenant('recordings_items', $ctx)->update((string) $row['id'], [
                    'transcript_status' => 'removed',
                ]);
            }
        }
        if ($sourceType === 'voicemail' || str_contains($sourceType, 'voicemail')) {
            try {
                $this->factory->tenant('vm_messages', $ctx)->update($sourceId, [
                    'transcript_status' => 'removed',
                ]);
            } catch (\Throwable) {
            }
        }
        foreach ($this->factory->tenant('captainai_jobs', $ctx)->all() as $job) {
            if ((string) ($job['source_type'] ?? '') === $sourceType && (string) ($job['source_id'] ?? '') === $sourceId) {
                $this->factory->tenant('captainai_jobs', $ctx)->delete((string) $job['id']);
            }
        }
    }

    private function audioUrl(string $sourceType, string $sourceId): ?string
    {
        if ($sourceId === '') {
            return null;
        }
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            return '/api/v1/recordings/' . rawurlencode($sourceId);
        }
        if ($sourceType === 'voicemail') {
            return '/api/v1/voicemail/messages/' . rawurlencode($sourceId) . '/audio';
        }

        return null;
    }

    public function entitledTenantId(): string
    {
        return $this->requireEntitledTenant();
    }

    private function requireEntitledTenant(): string
    {
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        if (!$this->policy->tenantEntitled($tenantId)) {
            throw new AccessDeniedException('captainai.read');
        }

        return $tenantId;
    }

}
