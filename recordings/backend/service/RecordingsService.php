<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Recordings\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ListPage;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Http\SessionSurface;
use CaptainPbx\CaptainCore\Media\RecordingLocator;
use CaptainPbx\CaptainCore\Media\RecordingPolicy;
use CaptainPbx\CaptainCore\Media\RecordingPolicySnapshot;
use CaptainPbx\CaptainCore\Media\RecordingRef;
use CaptainPbx\CaptainCore\Media\TenantMediaPaths;
use CaptainPbx\CaptainCore\Media\TranscriptionRequest;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Telephony\CallRecordScope;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use Symfony\Component\HttpFoundation\RequestStack;

final class RecordingsService implements RecordingLocator, RecordingPolicy
{
    private const UNITS = ['days', 'weeks', 'months'];
    private const NOTICES = ['off', 'tone', 'prompt'];
    private const MASTERS = ['follow', 'off', 'always'];
    private const GLANCE_TTL = 90;
    private const STATUSES = ['ready', 'empty', 'discarded', 'missing', 'uploading'];
    private const LOCATIONS = ['local', 'cloud', 'local_and_cloud'];

    /** @var object|null phpredis client when REDIS_URL is reachable */
    private $redis = null;
    private bool $redisTried = false;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TenantMediaPaths $paths,
        private readonly CallRecordScope $callScope,
        private readonly RequestStack $requestStack,
        private readonly Connection $connection,
        private readonly TenantLookup $tenants,
        private readonly PromptLookup $prompts,
        private readonly AuditHook $audit,
        private readonly SecretBox $secrets,
        private readonly RecordingsCloud $cloud,
        private readonly TranscriptionRequest $transcription,
    ) {
    }

    public function snapshot(string $tenantId): RecordingPolicySnapshot
    {
        $ctx = TenantContext::forTenant($tenantId);
        $row = $this->settingsRow($ctx);
        $notice = (string) ($row['notice'] ?? 'off');
        $promptPath = null;
        $pid = trim((string) ($row['notice_prompt_id'] ?? ''));
        if ($notice === 'prompt' && $pid !== '') {
            $promptPath = $this->prompts->playbackPath($ctx, $pid);
        }

        $master = strtolower(trim((string) ($row['master'] ?? 'follow')));

        return new RecordingPolicySnapshot(
            in_array($notice, self::NOTICES, true) ? $notice : 'off',
            $promptPath,
            !empty($row['split_channels']),
            in_array($master, self::MASTERS, true) ? $master : 'follow',
        );
    }

    public function locate(string $tenantId, string $linkedid): ?RecordingRef
    {
        $linkedid = $this->safeLinkedid($linkedid);
        if ($linkedid === '') {
            return null;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $rows = $this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $linkedid]);
        if ($rows === []) {
            return $this->refFromDisk($ctx, $linkedid);
        }

        return $this->refFromRow($ctx, $rows[0]);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function report(array $query): array
    {
        $this->auth('recordings.read');
        $ctx = $this->current->requireTenant();
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        $includeTotal = ListPage::flag($query['include_total'] ?? true);
        [$where, $params] = $this->reportWhere($ctx, $query, false);
        $from = ' FROM ' . $this->qi('recordings_items') . ' i LEFT JOIN ' . $this->qi('cdr_records')
            . ' c ON c.' . $this->qi('tenant_id') . ' = i.' . $this->qi('tenant_id')
            . ' AND c.' . $this->qi('linkedid') . ' = i.' . $this->qi('linkedid');
        $total = null;
        if ($includeTotal) {
            $count = $this->connection->selectOne('SELECT COUNT(*) AS n' . $from . $where, $params);
            $total = (int) ($count['n'] ?? 0);
        }
        $sql = 'SELECT i.*, c.id AS cdr_id, c.source AS cdr_source, c.destination AS cdr_destination,'
            . ' c.original_destination AS cdr_original, c.direction AS cdr_direction, c.did AS cdr_did,'
            . ' c.disposition AS cdr_disposition, c.start_at AS cdr_start, c.billsec AS cdr_billsec,'
            . ' c.duration AS cdr_duration'
            . $from . $where
            . $this->reportOrder($query)
            . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . (int) $window['offset'];
        $rows = $this->connection->select($sql, $params);
        $slice = ListPage::slice($rows, $perPage);
        $totals = ListPage::totals($total, $window['page'], $perPage, count($slice['items']), $slice['has_more'], $window['capped']);
        $items = [];
        foreach ($slice['items'] as $row) {
            $items[] = $this->publicReportRow($row);
        }

        return [
            'items' => $items,
            'total' => $totals['total'],
            'page' => $window['page'],
            'per_page' => $perPage,
            'page_count' => $totals['page_count'],
            'has_more' => $slice['has_more'],
        ];
    }

    /**
     * Cached glance totals from recordings_items + CDR. Never walks the disk.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function summary(array $query): array
    {
        $this->auth('recordings.read');
        $ctx = $this->current->requireTenant();
        $cacheKey = $this->summaryCacheKey($ctx, $query);
        $hit = $this->cacheGet($cacheKey);
        if (is_array($hit)) {
            $hit['cached'] = true;

            return $hit;
        }
        $payload = $this->computeSummary($ctx, $query);
        $payload['cached'] = false;
        $this->cacheSet($cacheKey, $payload, self::GLANCE_TTL);

        return $payload;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function files(array $query): array
    {
        $this->auth('recordings.read');
        $ctx = $this->current->requireTenant();
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        $status = strtolower(trim((string) ($query['status'] ?? 'all')));
        $predicates = [];
        if (in_array($status, ['ready', 'empty', 'discarded', 'missing', 'uploading'], true)) {
            $predicates[] = ['status', '=', $status];
        }
        $own = $this->ownLinkedids($ctx);
        if ($own !== null) {
            if ($own === []) {
                return [
                    'items' => [],
                    'total' => 0,
                    'page' => $window['page'],
                    'per_page' => $perPage,
                    'page_count' => 1,
                    'has_more' => false,
                    'bytes_used' => 0,
                    'retain' => $this->publicSettings($ctx),
                ];
            }
            $predicates[] = ['linkedid', 'IN', array_keys($own)];
        }
        $itemsRepo = $this->factory->tenant('recordings_items', $ctx);
        $rows = $itemsRepo->filter(
            $predicates,
            'created_at',
            'DESC',
            $perPage + 1,
            $window['offset'],
        );
        $slice = ListPage::slice($rows, $perPage);
        $counted = $itemsRepo->filterPageCount($predicates);
        $totals = ListPage::totals($counted, $window['page'], $perPage, count($slice['items']), $slice['has_more'], $window['capped']);
        $sum = $this->connection->selectOne(
            'SELECT COALESCE(SUM(' . $this->qi('bytes') . '), 0) AS n FROM ' . $this->qi('recordings_items')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ? AND ' . $this->qi('status') . ' = ?',
            [$ctx->tenantId(), 'ready'],
        );
        $bytes = (int) ($sum['n'] ?? 0);
        $items = [];
        foreach ($slice['items'] as $row) {
            $items[] = $this->publicFileRow($row);
        }

        return [
            'items' => $items,
            'total' => $totals['total'],
            'page' => $window['page'],
            'per_page' => $perPage,
            'page_count' => $totals['page_count'],
            'has_more' => $slice['has_more'],
            'bytes_used' => $bytes,
            'retain' => $this->publicSettings($ctx),
        ];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }
        $ctx = $this->current->requireTenant();

        return [
            'settings' => $this->publicSettings($ctx),
            'tars' => $this->listTars($ctx),
            'cloud' => $this->cloud->publicSettings($ctx),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveSettings(array $payload): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }
        $ctx = $this->current->requireTenant();
        $existing = $this->settingsRow($ctx);
        $discard = array_key_exists('discard_empty', $payload) ? !empty($payload['discard_empty']) : !empty($existing['discard_empty']);
        $minBytes = (int) ($payload['min_bytes'] ?? $existing['min_bytes'] ?? 1024);
        $minBytes = max(0, min(1_000_000, $minBytes));
        $retainCount = (int) ($payload['retain_count'] ?? $existing['retain_count'] ?? 90);
        $retainCount = max(1, min(3650, $retainCount));
        $retainUnit = strtolower(trim((string) ($payload['retain_unit'] ?? $existing['retain_unit'] ?? 'days')));
        if (!in_array($retainUnit, self::UNITS, true)) {
            throw new ValidationException(['retain_unit' => ['invalid']]);
        }
        $notice = strtolower(trim((string) ($payload['notice'] ?? $existing['notice'] ?? 'off')));
        if (!in_array($notice, self::NOTICES, true)) {
            throw new ValidationException(['notice' => ['invalid']]);
        }
        $master = strtolower(trim((string) ($payload['master'] ?? $existing['master'] ?? 'follow')));
        if (!in_array($master, self::MASTERS, true)) {
            throw new ValidationException(['master' => ['invalid']]);
        }
        $promptId = trim((string) ($payload['notice_prompt_id'] ?? $existing['notice_prompt_id'] ?? ''));
        $tarKeep = (int) ($payload['tar_keep'] ?? $existing['tar_keep'] ?? 12);
        $tarKeep = max(1, min(100, $tarKeep));
        $fields = [
            'discard_empty' => $discard ? 1 : 0,
            'min_bytes' => $minBytes,
            'retain_count' => $retainCount,
            'retain_unit' => $retainUnit,
            'auto_rotate' => 0,
            'archive_tar' => !empty($payload['archive_tar'] ?? $existing['archive_tar'] ?? 0) ? 1 : 0,
            'tar_keep' => $tarKeep,
            'master' => $master,
            'notice' => $notice,
            'notice_prompt_id' => $promptId !== '' ? $promptId : null,
            'split_channels' => !empty($payload['split_channels'] ?? $existing['split_channels'] ?? 0) ? 1 : 0,
            'encrypt_at_rest' => !empty($existing['encrypt_at_rest']) ? 1 : 0,
            'keep_local_after_cloud' => !empty($payload['keep_local_after_cloud'] ?? $existing['keep_local_after_cloud'] ?? 1) ? 1 : 0,
            'transcribe' => !empty($existing['transcribe']) ? 1 : 0,
            'file_key_enc' => $existing['file_key_enc'] ?? null,
        ];
        $rows = $this->factory->tenant('recordings_settings', $ctx)->all();
        if ($rows === []) {
            $this->factory->tenant('recordings_settings', $ctx)->insert($fields);
        } else {
            $this->factory->tenant('recordings_settings', $ctx)->update((string) $rows[0]['id'], $fields);
        }
        $this->bumpCache($ctx->tenantId());

        return $this->publicSettings($ctx);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function saveCloud(array $payload): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }

        $ctx = $this->current->requireTenant();
        $saved = $this->cloud->save($ctx, $payload);
        $this->bumpCache($ctx->tenantId());

        return $saved;
    }

    /** @return array{path: string, mime: string, filename: string, ephemeral: bool} */
    public function stream(string $linkedid, bool $download = false): array
    {
        $this->auth('recordings.read');
        $ctx = $this->current->requireTenant();
        $ref = $this->requirePlayable($ctx, $linkedid);
        $this->audit->record(new AuditEvent(
            $download ? 'recording.download' : 'recording.play',
            'call_recordings',
            TableKind::TENANT,
            $ref->linkedid,
            $ctx->tenantId(),
            null,
            ['linkedid' => $ref->linkedid],
        ));
        $path = $ref->localPath;
        $ephemeral = false;
        if ($path === null || !is_file($path)) {
            $tmp = $this->cloud->downloadToTemp($ctx, $ref);
            if ($tmp === null) {
                throw new NotFoundException('Recording not found');
            }
            $path = $tmp;
            $ephemeral = true;
        }
        $name = $download ? $this->downloadName($ctx, $ref) : basename($path);

        return ['path' => $path, 'mime' => 'audio/wav', 'filename' => $name, 'ephemeral' => $ephemeral];
    }

    /** @return array{indexed: int, discarded: int} */
    public function indexNow(): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }

        return $this->indexTenant($this->current->requireTenant(), true);
    }

    /** @param list<string> $linkedids */
    public function deleteMany(array $linkedids): int
    {
        $this->auth('recordings.write');
        $ctx = $this->current->requireTenant();
        $n = 0;
        foreach ($linkedids as $id) {
            if ($this->deleteOne($ctx, (string) $id)) {
                $n++;
            }
        }
        if ($n > 0) {
            $this->bumpCache($ctx->tenantId());
        }

        return $n;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{filename: string, content_type: string, body: string}
     */
    public function export(array $query): array
    {
        $this->auth('recordings.read');
        $page = $this->report(array_merge($query, ['page' => 1, 'per_page' => 100, 'include_total' => false]));
        $headers = ['linkedid', 'start_at', 'source', 'destination', 'direction', 'did', 'disposition', 'billsec', 'bytes', 'status', 'location'];
        $lines = [implode(',', $headers)];
        foreach ($page['items'] as $item) {
            $lines[] = implode(',', [
                $this->csv((string) $item['linkedid']),
                $this->csv((string) ($item['start_at'] ?? '')),
                $this->csv((string) ($item['source'] ?? '')),
                $this->csv((string) ($item['destination'] ?? '')),
                $this->csv((string) ($item['direction'] ?? '')),
                $this->csv((string) ($item['did'] ?? '')),
                $this->csv((string) ($item['disposition'] ?? '')),
                $this->csv((string) ($item['billsec'] ?? 0)),
                $this->csv((string) ($item['bytes'] ?? 0)),
                $this->csv((string) ($item['status'] ?? '')),
                $this->csv((string) ($item['location'] ?? '')),
            ]);
        }
        $stamp = (new \DateTimeImmutable('now'))->format('Ymd_His');

        return [
            'filename' => 'recordings_' . $stamp . '.csv',
            'content_type' => 'text/csv; charset=UTF-8',
            'body' => implode("\n", $lines) . "\n",
        ];
    }

    /** @return array{indexed: int, discarded: int} */
    public function reconcileAll(): array
    {
        $indexed = 0;
        $discarded = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $r = $this->indexTenant($ctx, true);
            $indexed += $r['indexed'];
            $discarded += $r['discarded'];
            $this->maybeTranscribe($ctx);
            $this->cloud->syncTenant($ctx);
        }

        return ['indexed' => $indexed, 'discarded' => $discarded];
    }

    /** @return array{archived: int, tars: int} */
    public function archiveAll(): array
    {
        $archived = 0;
        $tars = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $r = $this->archiveTenant($ctx);
            $archived += $r['archived'];
            if ($r['tar'] !== null) {
                $tars++;
            }
        }

        return ['archived' => $archived, 'tars' => $tars];
    }

    /**
     * @return array{archived: int, tar: array<string, mixed>|null, tars: list<array<string, mixed>>}
     */
    public function archiveNow(): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }
        $ctx = $this->current->requireTenant();
        $r = $this->archiveTenant($ctx);

        return [
            'archived' => $r['archived'],
            'tar' => $r['tar'],
            'tars' => $this->listTars($ctx),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function tars(): array
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }

        return $this->listTars($this->current->requireTenant());
    }

    public function deleteTar(string $id): void
    {
        $this->auth('recordings.admin');
        if ($this->portalOwnOnly()) {
            throw new AccessDeniedException('recordings.admin');
        }
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('recordings_tars', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Archive not found');
        }
        $base = $this->paths->recordingsDir($ctx->tenantId());
        $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
        if ($rel !== '') {
            $full = $this->paths->assertUnder($base, $base . '/' . $rel);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        $this->factory->tenant('recordings_tars', $ctx)->delete((string) $row['id']);
        $this->audit->record(new AuditEvent(
            'recording.tar.delete',
            'call_recordings',
            TableKind::TENANT,
            (string) $row['id'],
            $ctx->tenantId(),
            null,
            ['filename' => (string) ($row['filename'] ?? ''), 'bytes' => (int) ($row['bytes'] ?? 0)],
        ));
        $this->bumpCache($ctx->tenantId());
    }

    /**
     * Pack recordings older than the keep window into one tar. Never deletes tar balls.
     *
     * @return array{archived: int, tar: array<string, mixed>|null}
     */
    public function archiveTenant(TenantContext $ctx): array
    {
        $settings = $this->settingsRow($ctx);
        if (empty($settings['archive_tar'])) {
            return ['archived' => 0, 'tar' => null];
        }
        $days = $this->retainDays($ctx, $settings);
        $cutoff = (new \DateTimeImmutable('now'))->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $candidates = [];
        foreach ($this->factory->tenant('recordings_items', $ctx)->where(['status' => 'ready']) as $row) {
            $created = (string) ($row['created_at'] ?? '');
            if ($created === '' || $created > $cutoff) {
                continue;
            }
            $candidates[] = $row;
        }
        if ($candidates === []) {
            return ['archived' => 0, 'tar' => null];
        }
        $base = $this->paths->recordingsDir($ctx->tenantId());
        $archiveDir = $this->paths->ensureDir($base . '/archive');
        $filename = 'recordings-' . (new \DateTimeImmutable('now'))->format('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.tar';
        $fullTar = $archiveDir . '/' . $filename;
        $building = $fullTar . '.building';
        if (is_file($building)) {
            @unlink($building);
        }
        if (!class_exists(\PharData::class)) {
            throw new ValidationException(['archive_tar' => ['unavailable']]);
        }
        $phar = new \PharData($building);
        $packed = [];
        foreach ($candidates as $row) {
            $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
            if ($rel === '' || str_starts_with($rel, 'archive/')) {
                continue;
            }
            $wav = $this->paths->assertUnder($base, $base . '/' . $rel);
            if (!is_file($wav)) {
                continue;
            }
            $phar->addFile($wav, $rel);
            $stem = preg_replace('/\.wav$/i', '', $wav) ?? $wav;
            foreach (['-in.wav', '-out.wav'] as $side) {
                $extra = $stem . $side;
                if (is_file($extra)) {
                    $phar->addFile($extra, preg_replace('/\.wav$/i', $side, $rel) ?? $rel);
                }
            }
            $packed[] = $row;
        }
        unset($phar);
        if ($packed === []) {
            @unlink($building);

            return ['archived' => 0, 'tar' => null];
        }
        if (!@rename($building, $fullTar) && is_file($building)) {
            @unlink($building);
            throw new ValidationException(['archive_tar' => ['write_failed']]);
        }
        foreach ($packed as $row) {
            $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
            $wav = $base . '/' . $rel;
            if (is_file($wav)) {
                @unlink($wav);
            }
            $stem = preg_replace('/\.wav$/i', '', $wav) ?? $wav;
            foreach (['-in.wav', '-out.wav'] as $side) {
                if (is_file($stem . $side)) {
                    @unlink($stem . $side);
                }
            }
            $this->factory->tenant('recordings_items', $ctx)->delete((string) $row['id']);
        }
        $bytes = is_file($fullTar) ? (int) filesize($fullTar) : 0;
        $this->factory->tenant('recordings_tars', $ctx)->insert([
            'filename' => $filename,
            'relative_path' => 'archive/' . $filename,
            'bytes' => $bytes,
            'recording_count' => count($packed),
        ]);
        $this->audit->record(new AuditEvent(
            'recording.tar.create',
            'call_recordings',
            TableKind::TENANT,
            $filename,
            $ctx->tenantId(),
            null,
            ['filename' => $filename, 'count' => count($packed), 'bytes' => $bytes],
        ));
        $this->bumpCache($ctx->tenantId());
        $created = $this->factory->tenant('recordings_tars', $ctx)->where(['filename' => $filename]);

        return [
            'archived' => count($packed),
            'tar' => $created !== [] ? $this->publicTarRow($created[0]) : null,
        ];
    }

    /** @return array{indexed: int, discarded: int} */
    public function indexTenant(TenantContext $ctx, bool $applyDiscard = true): array
    {
        $tenantId = $ctx->tenantId();
        $base = $this->paths->recordingsDir($tenantId);
        $indexed = 0;
        $discarded = 0;
        if (!is_dir($base)) {
            return ['indexed' => 0, 'discarded' => 0];
        }
        $settings = $this->settingsRow($ctx);
        $min = (int) ($settings['min_bytes'] ?? 1024);
        $discardEmpty = $applyDiscard && !empty($settings['discard_empty']);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (!str_ends_with(strtolower($name), '.wav') || str_contains($name, '-in.') || str_contains($name, '-out.')) {
                continue;
            }
            $rel = ltrim(substr($file->getPathname(), strlen(rtrim($base, '/'))), '/');
            if (str_starts_with($rel, 'archive/')) {
                continue;
            }
            $linkedid = preg_replace('/\.wav$/i', '', $name) ?? '';
            $linkedid = $this->safeLinkedid($linkedid);
            if ($linkedid === '') {
                continue;
            }
            $full = $file->getPathname();
            $rel = ltrim(substr($full, strlen(rtrim($base, '/'))), '/');
            $bytes = (int) $file->getSize();
            $status = 'ready';
            if ($bytes <= 0 || $bytes < $min) {
                if ($discardEmpty) {
                    @unlink($full);
                    $status = 'discarded';
                    $discarded++;
                } else {
                    $status = 'empty';
                }
            }
            $cdr = $this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $linkedid]);
            $cdrId = $cdr !== [] ? (string) $cdr[0]['id'] : null;
            if ($cdrId !== null && $status === 'ready') {
                $this->factory->tenant('cdr_records', $ctx)->update($cdrId, [
                    'recording_uniqueid' => $linkedid,
                    'recording_relative' => $rel,
                ]);
            }
            $existing = $this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $linkedid]);
            $fields = [
                'linkedid' => $linkedid,
                'uniqueid' => $cdr !== [] ? (string) ($cdr[0]['uniqueid'] ?? $linkedid) : $linkedid,
                'cdr_record_id' => $cdrId,
                'relative_path' => $rel,
                'bytes' => $bytes,
                'duration_ms' => $cdr !== [] ? (int) ($cdr[0]['billsec'] ?? 0) * 1000 : 0,
                'location' => 'local',
                'status' => $status,
                'legal_hold' => $existing !== [] ? (int) ($existing[0]['legal_hold'] ?? 0) : 0,
                'encrypted' => 0,
                'transcript_status' => $existing !== [] ? (string) ($existing[0]['transcript_status'] ?? 'none') : 'none',
                'cloud_key' => $existing !== [] ? ($existing[0]['cloud_key'] ?? null) : null,
            ];
            if ($existing === []) {
                $this->factory->tenant('recordings_items', $ctx)->insert($fields);
            } else {
                $this->factory->tenant('recordings_items', $ctx)->update((string) $existing[0]['id'], $fields);
            }
            $indexed++;
        }
        $this->bumpCache($ctx->tenantId());

        return ['indexed' => $indexed, 'discarded' => $discarded];
    }

    private function maybeTranscribe(TenantContext $ctx): void
    {
        // Captain AI owns entitlement / tenant / user policy; recordings only enqueue when STT is wired.
        if (!$this->transcription->supported()) {
            return;
        }
        foreach ($this->factory->tenant('recordings_items', $ctx)->where(['status' => 'ready']) as $row) {
            if ((string) ($row['transcript_status'] ?? 'none') !== 'none') {
                continue;
            }
            $ref = $this->locate($ctx->tenantId(), (string) $row['linkedid']);
            $audio = $ref?->localPath;
            if ($audio === null || $audio === '') {
                continue;
            }
            $this->transcription->enqueue($ctx->tenantId(), 'call_recording', (string) $row['linkedid'], $audio);
        }
    }

    private function requirePlayable(TenantContext $ctx, string $linkedid): RecordingRef
    {
        if (!$this->allowedLinkedid($ctx, $linkedid)) {
            throw new NotFoundException('Recording not found');
        }
        $ref = $this->locate($ctx->tenantId(), $linkedid);
        if ($ref === null || !$ref->playable()) {
            throw new NotFoundException('Recording not found');
        }
        $cdr = $this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $this->safeLinkedid($linkedid)]);
        if ($cdr !== [] && !$this->rowPlayable([
            'status' => $ref->status,
            'bytes' => $ref->bytes,
            'cdr_billsec' => $cdr[0]['billsec'] ?? 0,
            'cdr_disposition' => $cdr[0]['disposition'] ?? '',
        ])) {
            throw new NotFoundException('Recording not found');
        }

        return $ref;
    }

    private function allowedLinkedid(TenantContext $ctx, string $linkedid): bool
    {
        $allowed = $this->ownLinkedids($ctx);
        if ($allowed === null) {
            return true;
        }

        return isset($allowed[$this->safeLinkedid($linkedid)]);
    }

    /** @return array<string, true>|null */
    private function ownLinkedids(TenantContext $ctx): ?array
    {
        if (!$this->portalOwnOnly()) {
            return null;
        }
        $nums = $this->callScope->ownNumbers($this->session->requireIdentity()->id);
        if ($nums === []) {
            return [];
        }
        $out = [];
        foreach ($this->factory->tenant('cdr_records', $ctx)->all() as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $orig = (string) ($row['original_destination'] ?? '');
            if (!in_array($src, $nums, true) && !in_array($dst, $nums, true) && !in_array($orig, $nums, true)) {
                continue;
            }
            $lid = $this->safeLinkedid((string) ($row['linkedid'] ?? ''));
            if ($lid !== '') {
                $out[$lid] = true;
            }
        }

        return $out;
    }

    private function deleteOne(TenantContext $ctx, string $linkedid, bool $fromPurge = false): bool
    {
        $linkedid = $this->safeLinkedid($linkedid);
        if ($linkedid === '' || (!$fromPurge && !$this->allowedLinkedid($ctx, $linkedid))) {
            return false;
        }
        $rows = $this->factory->tenant('recordings_items', $ctx)->where(['linkedid' => $linkedid]);
        if ($rows === []) {
            return false;
        }
        $row = $rows[0];
        $base = $this->paths->recordingsDir($ctx->tenantId());
        $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
        if ($rel !== '') {
            $full = $this->paths->assertUnder($base, $base . '/' . $rel);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        $this->cloud->deleteObject($ctx, $row);
        $this->factory->tenant('recordings_items', $ctx)->delete((string) $row['id']);
        $this->audit->record(new AuditEvent(
            $fromPurge ? 'recording.purge' : 'recording.delete',
            'call_recordings',
            TableKind::TENANT,
            $linkedid,
            $ctx->tenantId(),
            null,
            ['linkedid' => $linkedid, 'bytes' => (int) ($row['bytes'] ?? 0)],
        ));

        return true;
    }

    private function refFromRow(TenantContext $ctx, array $row): RecordingRef
    {
        $base = $this->paths->recordingsDir($ctx->tenantId());
        $rel = ltrim((string) ($row['relative_path'] ?? ''), '/');
        $local = null;
        if ($rel !== '') {
            $full = $base . '/' . $rel;
            if (is_file($full)) {
                $local = $full;
            }
        }
        $cloudKey = isset($row['cloud_key']) && is_string($row['cloud_key']) && $row['cloud_key'] !== ''
            ? (string) $row['cloud_key']
            : null;

        return new RecordingRef(
            (string) $row['linkedid'],
            $rel,
            (int) ($row['bytes'] ?? 0),
            (int) ($row['duration_ms'] ?? 0),
            (string) ($row['location'] ?? 'local'),
            (string) ($row['status'] ?? 'missing'),
            false,
            !empty($row['encrypted']),
            (string) ($row['transcript_status'] ?? 'none'),
            $local,
            $cloudKey,
        );
    }

    private function refFromDisk(TenantContext $ctx, string $linkedid): ?RecordingRef
    {
        $base = $this->paths->recordingsDir($ctx->tenantId());
        $candidates = [];
        $cdr = $this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $linkedid]);
        if ($cdr !== []) {
            $rel = ltrim((string) ($cdr[0]['recording_relative'] ?? ''), '/');
            if ($rel !== '') {
                $candidates[] = $base . '/' . $rel;
            }
            $start = (string) ($cdr[0]['start_at'] ?? '');
            if (strlen($start) >= 7) {
                $candidates[] = $base . '/' . substr($start, 0, 4) . '/' . substr($start, 5, 2) . '/' . $linkedid . '.wav';
            }
        }
        $now = new \DateTimeImmutable('now');
        $candidates[] = $base . '/' . $now->format('Y/m') . '/' . $linkedid . '.wav';
        $candidates[] = $base . '/' . $now->modify('-1 month')->format('Y/m') . '/' . $linkedid . '.wav';
        foreach (array_unique($candidates) as $full) {
            if (!is_file($full)) {
                continue;
            }
            $rel = ltrim(substr($full, strlen(rtrim($base, '/'))), '/');
            $bytes = (int) filesize($full);

            return new RecordingRef(
                $linkedid,
                $rel,
                $bytes,
                0,
                'local',
                $bytes > 0 ? 'ready' : 'empty',
                false,
                false,
                'none',
                $full,
                null,
            );
        }

        return null;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function reportOrder(array $query): string
    {
        $sort = strtolower(trim((string) ($query['sort'] ?? 'when')));
        $dir = strtolower(trim((string) ($query['dir'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';
        $expr = match ($sort) {
            'len', 'talk', 'duration', 'billsec' => 'COALESCE(c.' . $this->qi('billsec') . ', 0)',
            'size', 'bytes' => 'i.' . $this->qi('bytes'),
            default => 'COALESCE(c.' . $this->qi('start_at') . ', i.' . $this->qi('created_at') . ')',
        };

        return ' ORDER BY ' . $expr . ' ' . $dir . ', i.' . $this->qi('id') . ' ' . $dir;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: string, 1: list<mixed>}
     */
    private function reportWhere(TenantContext $ctx, array $query, bool $includeEmpty): array
    {
        $clauses = ['i.' . $this->qi('tenant_id') . ' = ?'];
        $params = [$ctx->tenantId()];
        $status = strtolower(trim((string) ($query['status'] ?? '')));
        if ($status === 'all') {
            // Glance and explicit "all statuses" keep empty MixMonitor rows.
        } elseif (in_array($status, self::STATUSES, true)) {
            $clauses[] = 'i.' . $this->qi('status') . ' = ?';
            $params[] = $status;
        } elseif (!$includeEmpty) {
            $clauses[] = 'i.' . $this->qi('status') . ' = ?';
            $params[] = 'ready';
        }
        $location = strtolower(trim((string) ($query['location'] ?? '')));
        if (in_array($location, self::LOCATIONS, true)) {
            $clauses[] = 'i.' . $this->qi('location') . ' = ?';
            $params[] = $location;
        }
        $own = $this->ownLinkedids($ctx);
        if ($own !== null) {
            if ($own === []) {
                $clauses[] = '1 = 0';
            } else {
                $ph = implode(',', array_fill(0, count($own), '?'));
                $clauses[] = 'i.' . $this->qi('linkedid') . ' IN (' . $ph . ')';
                foreach (array_keys($own) as $id) {
                    $params[] = $id;
                }
            }
        }
        $from = trim((string) ($query['from'] ?? ''));
        if ($from !== '') {
            $clauses[] = 'COALESCE(c.' . $this->qi('start_at') . ', i.' . $this->qi('created_at') . ') >= ?';
            $params[] = $from;
        }
        $to = trim((string) ($query['to'] ?? ''));
        if ($to !== '') {
            $clauses[] = 'COALESCE(c.' . $this->qi('start_at') . ', i.' . $this->qi('created_at') . ') <= ?';
            $params[] = $to;
        }
        $dir = strtolower(trim((string) ($query['direction'] ?? '')));
        if (in_array($dir, ['inbound', 'outbound', 'internal'], true)) {
            $clauses[] = 'c.' . $this->qi('direction') . ' = ?';
            $params[] = $dir;
        }
        $disp = strtoupper(trim((string) ($query['disposition'] ?? '')));
        if ($disp !== '') {
            $clauses[] = 'c.' . $this->qi('disposition') . ' = ?';
            $params[] = $disp;
        }
        $did = trim((string) ($query['did'] ?? ''));
        if ($did !== '') {
            $clauses[] = 'c.' . $this->qi('did') . ' = ?';
            $params[] = $did;
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $clauses[] = '(c.' . $this->qi('source') . ' LIKE ? OR c.' . $this->qi('destination') . ' LIKE ? OR i.' . $this->qi('linkedid') . ' LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $minSec = (int) ($query['min_seconds'] ?? 0);
        if ($minSec > 0) {
            $clauses[] = 'COALESCE(c.' . $this->qi('billsec') . ', 0) >= ?';
            $params[] = $minSec;
        }
        $queue = trim((string) ($query['queue'] ?? ''));
        if ($queue !== '') {
            $clauses[] = 'EXISTS (SELECT 1 FROM ' . $this->qi('queue_call_facts') . ' q WHERE q.' . $this->qi('tenant_id')
                . ' = i.' . $this->qi('tenant_id') . ' AND q.' . $this->qi('linkedid') . ' = i.' . $this->qi('linkedid')
                . ' AND q.' . $this->qi('queue_name') . ' = ?)';
            $params[] = $queue;
        }

        return [' WHERE ' . implode(' AND ', $clauses), $params];
    }

    /** @param array<string, mixed> $row */
    private function rowPlayable(array $row): bool
    {
        if ((string) ($row['status'] ?? '') !== 'ready' || (int) ($row['bytes'] ?? 0) <= 0) {
            return false;
        }
        if ((int) ($row['cdr_billsec'] ?? $row['billsec'] ?? 0) > 0) {
            return true;
        }
        $disp = strtoupper(trim((string) ($row['cdr_disposition'] ?? $row['disposition'] ?? '')));

        return $disp === 'ANSWERED' || $disp === 'ANSWER';
    }

    /** @param array<string, mixed> $row */
    private function publicReportRow(array $row): array
    {
        $linked = (string) ($row['linkedid'] ?? '');
        $playable = $this->rowPlayable($row);

        return [
            'linkedid' => $linked,
            'cdr_id' => $row['cdr_id'] !== null && (string) $row['cdr_id'] !== '' ? (string) $row['cdr_id'] : null,
            'start_at' => $row['cdr_start'] ?? ($row['created_at'] ?? null),
            'source' => (string) ($row['cdr_source'] ?? ''),
            'destination' => (string) ($row['cdr_destination'] ?? ''),
            'original_destination' => $row['cdr_original'] ?? null,
            'direction' => (string) ($row['cdr_direction'] ?? ''),
            'did' => $row['cdr_did'] ?? null,
            'disposition' => (string) ($row['cdr_disposition'] ?? ''),
            'billsec' => (int) ($row['cdr_billsec'] ?? 0),
            'duration' => (int) ($row['cdr_duration'] ?? 0),
            'bytes' => (int) ($row['bytes'] ?? 0),
            'status' => (string) ($row['status'] ?? ''),
            'location' => (string) ($row['location'] ?? 'local'),
            'transcript_status' => (string) ($row['transcript_status'] ?? 'none'),
            'playable' => $playable,
            'stream_url' => $playable ? '/api/v1/recordings/' . rawurlencode($linked) : null,
            'download_url' => $playable ? '/api/v1/recordings/' . rawurlencode($linked) . '/download' : null,
        ];
    }

    /** @param array<string, mixed> $row */
    private function publicFileRow(array $row): array
    {
        $linked = (string) ($row['linkedid'] ?? '');

        return [
            'linkedid' => $linked,
            'relative' => (string) ($row['relative_path'] ?? ''),
            'bytes' => (int) ($row['bytes'] ?? 0),
            'status' => (string) ($row['status'] ?? ''),
            'location' => (string) ($row['location'] ?? 'local'),
            'created_at' => $row['created_at'] ?? null,
            'stream_url' => $this->rowPlayable($row)
                ? '/api/v1/recordings/' . rawurlencode($linked)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function publicSettings(TenantContext $ctx): array
    {
        $row = $this->settingsRow($ctx);

        return [
            'discard_empty' => !empty($row['discard_empty']),
            'min_bytes' => (int) ($row['min_bytes'] ?? 1024),
            'retain_count' => (int) ($row['retain_count'] ?? 90),
            'retain_unit' => (string) ($row['retain_unit'] ?? 'days'),
            'auto_rotate' => false,
            'archive_tar' => !empty($row['archive_tar']),
            'tar_keep' => max(1, min(100, (int) ($row['tar_keep'] ?? 12))),
            'master' => in_array(strtolower(trim((string) ($row['master'] ?? 'follow'))), self::MASTERS, true)
                ? strtolower(trim((string) ($row['master'] ?? 'follow')))
                : 'follow',
            'notice' => (string) ($row['notice'] ?? 'off'),
            'notice_prompt_id' => $row['notice_prompt_id'] ?? null,
            'split_channels' => !empty($row['split_channels']),
            'encrypt_at_rest' => false,
            'keep_local_after_cloud' => !empty($row['keep_local_after_cloud']),
            'transcribe' => false,
            'retain_days' => $this->retainDays($ctx, $row),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function listTars(TenantContext $ctx): array
    {
        try {
            $rows = $this->factory->tenant('recordings_tars', $ctx)->all();
        } catch (\Throwable) {
            return [];
        }
        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        });
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->publicTarRow($row);
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function publicTarRow(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'filename' => (string) ($row['filename'] ?? ''),
            'bytes' => (int) ($row['bytes'] ?? 0),
            'recording_count' => (int) ($row['recording_count'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function settingsRow(TenantContext $ctx): array
    {
        $rows = $this->factory->tenant('recordings_settings', $ctx)->all();
        if ($rows !== []) {
            return $rows[0];
        }

        return [
            'discard_empty' => 1,
            'min_bytes' => 1024,
            'retain_count' => 90,
            'retain_unit' => 'days',
            'auto_rotate' => 0,
            'archive_tar' => 0,
            'tar_keep' => 12,
            'master' => 'follow',
            'notice' => 'off',
            'notice_prompt_id' => null,
            'split_channels' => 0,
            'encrypt_at_rest' => 0,
            'keep_local_after_cloud' => 1,
            'transcribe' => 0,
            'file_key_enc' => null,
        ];
    }

    /** @param array<string, mixed> $settings */
    private function retainDays(TenantContext $ctx, array $settings): int
    {
        $count = max(1, (int) ($settings['retain_count'] ?? 90));
        $unit = (string) ($settings['retain_unit'] ?? 'days');
        $days = match ($unit) {
            'weeks' => $count * 7,
            'months' => $count * 30,
            default => $count,
        };
        $tenant = $this->factory->global('tenants_tenants')->find($ctx->tenantId());
        if ($tenant !== null && isset($tenant['recordings_days']) && $tenant['recordings_days'] !== null && $tenant['recordings_days'] !== '') {
            $cap = (int) $tenant['recordings_days'];
            if ($cap > 0) {
                $days = min($days, $cap);
            }
        }

        return $days;
    }

    private function downloadName(TenantContext $ctx, RecordingRef $ref): string
    {
        $cdr = $this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $ref->linkedid]);
        $src = $cdr !== [] ? (string) ($cdr[0]['source'] ?? 'unknown') : 'unknown';
        $dst = $cdr !== [] ? (string) ($cdr[0]['destination'] ?? 'unknown') : 'unknown';
        $when = $cdr !== [] ? substr((string) ($cdr[0]['start_at'] ?? ''), 0, 10) : date('Y-m-d');
        $safe = static fn (string $s): string => preg_replace('/[^A-Za-z0-9._-]/', '_', $s) ?? 'x';

        return $safe($when) . '_' . $safe($src) . '_' . $safe($dst) . '_' . $safe($ref->linkedid) . '.wav';
    }

    private function safeLinkedid(string $value): string
    {
        $value = trim(str_replace(["\0", '..'], '', $value));

        return preg_match('/^[A-Za-z0-9._-]{1,80}$/', $value) === 1 ? $value : '';
    }

    private function portalOwnOnly(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request !== null && SessionSurface::fromRequest($request) === SessionSurface::Portal;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }

    private function qi(string $name): string
    {
        return $this->connection->quoteIdentifier($name);
    }

    private function csv(string $value): string
    {
        if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function computeSummary(TenantContext $ctx, array $query): array
    {
        $windowQuery = $query;
        unset($windowQuery['page'], $windowQuery['per_page'], $windowQuery['include_total'], $windowQuery['status']);
        $fromJoin = ' FROM ' . $this->qi('recordings_items') . ' i LEFT JOIN ' . $this->qi('cdr_records')
            . ' c ON c.' . $this->qi('tenant_id') . ' = i.' . $this->qi('tenant_id')
            . ' AND c.' . $this->qi('linkedid') . ' = i.' . $this->qi('linkedid');
        [$readyWhere, $readyParams] = $this->reportWhere($ctx, $windowQuery, false);
        [$allWhere, $allParams] = $this->reportWhere($ctx, array_merge($windowQuery, ['status' => 'all']), true);
        $kpi = $this->connection->selectOne(
            'SELECT COUNT(*) AS recordings,'
            . ' COALESCE(SUM(i.' . $this->qi('bytes') . '), 0) AS bytes,'
            . ' COALESCE(SUM(COALESCE(c.' . $this->qi('billsec') . ', 0)), 0) AS talk_seconds,'
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'inbound' THEN 1 ELSE 0 END) AS inbound,"
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'outbound' THEN 1 ELSE 0 END) AS outbound,"
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'internal' THEN 1 ELSE 0 END) AS internal,"
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . ' IS NULL OR c.' . $this->qi('direction') . " = '' THEN 1 ELSE 0 END) AS unknown"
            . $fromJoin . $readyWhere,
            $readyParams,
        ) ?? [];
        $direction = [
            ['key' => 'inbound', 'recordings' => (int) ($kpi['inbound'] ?? 0)],
            ['key' => 'outbound', 'recordings' => (int) ($kpi['outbound'] ?? 0)],
            ['key' => 'internal', 'recordings' => (int) ($kpi['internal'] ?? 0)],
            ['key' => 'unknown', 'recordings' => (int) ($kpi['unknown'] ?? 0)],
        ];
        $location = [];
        foreach ($this->connection->select(
            'SELECT COALESCE(i.' . $this->qi('location') . ", 'local') AS location, COUNT(*) AS recordings, COALESCE(SUM(i."
            . $this->qi('bytes') . '), 0) AS bytes'
            . $fromJoin . $readyWhere
            . ' GROUP BY i.' . $this->qi('location'),
            $readyParams,
        ) as $row) {
            $location[] = [
                'key' => (string) ($row['location'] ?? 'local'),
                'recordings' => (int) ($row['recordings'] ?? 0),
                'bytes' => (int) ($row['bytes'] ?? 0),
            ];
        }
        $status = [];
        foreach ($this->connection->select(
            'SELECT COALESCE(i.' . $this->qi('status') . ", 'missing') AS status, COUNT(*) AS recordings, COALESCE(SUM(i."
            . $this->qi('bytes') . '), 0) AS bytes'
            . $fromJoin . $allWhere
            . ' GROUP BY i.' . $this->qi('status'),
            $allParams,
        ) as $row) {
            $status[] = [
                'key' => (string) ($row['status'] ?? 'missing'),
                'recordings' => (int) ($row['recordings'] ?? 0),
                'bytes' => (int) ($row['bytes'] ?? 0),
            ];
        }
        $from = trim((string) ($query['from'] ?? ''));
        $to = trim((string) ($query['to'] ?? ''));
        $spanHours = 24 * 7;
        if ($from !== '' && $to !== '') {
            $a = strtotime($from);
            $b = strtotime($to);
            if ($a !== false && $b !== false && $b >= $a) {
                $spanHours = max(1, (int) ceil(($b - $a) / 3600));
            }
        }
        $hourly = $spanHours <= 48;
        $whenExpr = 'COALESCE(c.' . $this->qi('start_at') . ', i.' . $this->qi('created_at') . ')';
        $bucketExpr = $this->bucketExpr($whenExpr, $hourly);
        $volume = [];
        foreach ($this->connection->select(
            'SELECT ' . $bucketExpr . ' AS bucket, COUNT(*) AS recordings,'
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'inbound' THEN 1 ELSE 0 END) AS inbound,"
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'outbound' THEN 1 ELSE 0 END) AS outbound,"
            . ' SUM(CASE WHEN c.' . $this->qi('direction') . " = 'internal' THEN 1 ELSE 0 END) AS internal,"
            . ' COALESCE(SUM(i.' . $this->qi('bytes') . '), 0) AS bytes'
            . $fromJoin . $readyWhere
            . ' GROUP BY ' . $bucketExpr
            . ' ORDER BY bucket ASC',
            $readyParams,
        ) as $row) {
            $volume[] = [
                'bucket' => (string) ($row['bucket'] ?? ''),
                'recordings' => (int) ($row['recordings'] ?? 0),
                'inbound' => (int) ($row['inbound'] ?? 0),
                'outbound' => (int) ($row['outbound'] ?? 0),
                'internal' => (int) ($row['internal'] ?? 0),
                'bytes' => (int) ($row['bytes'] ?? 0),
            ];
        }

        return [
            'storage' => $this->storageTotals($ctx),
            'window' => [
                'recordings' => (int) ($kpi['recordings'] ?? 0),
                'bytes' => (int) ($kpi['bytes'] ?? 0),
                'talk_seconds' => (int) ($kpi['talk_seconds'] ?? 0),
                'inbound' => (int) ($kpi['inbound'] ?? 0),
                'outbound' => (int) ($kpi['outbound'] ?? 0),
                'internal' => (int) ($kpi['internal'] ?? 0),
                'unknown' => (int) ($kpi['unknown'] ?? 0),
            ],
            'direction' => $direction,
            'location' => $location,
            'status' => $status,
            'volume' => $this->fillVolumeBuckets($volume, $from, $to, $hourly),
            'grain' => $hourly ? 'hour' : 'day',
            'cache_ttl' => self::GLANCE_TTL,
        ];
    }

    /** @return array<string, int> */
    private function storageTotals(TenantContext $ctx): array
    {
        $clauses = [$this->qi('tenant_id') . ' = ?'];
        $params = [$ctx->tenantId()];
        $own = $this->ownLinkedids($ctx);
        if ($own !== null) {
            if ($own === []) {
                return [
                    'files' => 0,
                    'ready' => 0,
                    'empty' => 0,
                    'discarded' => 0,
                    'missing' => 0,
                    'bytes_ready' => 0,
                    'bytes_local' => 0,
                    'bytes_cloud' => 0,
                ];
            }
            $ph = implode(',', array_fill(0, count($own), '?'));
            $clauses[] = $this->qi('linkedid') . ' IN (' . $ph . ')';
            foreach (array_keys($own) as $id) {
                $params[] = $id;
            }
        }
        $st = $this->qi('status');
        $loc = $this->qi('location');
        $bytes = $this->qi('bytes');
        $row = $this->connection->selectOne(
            'SELECT COUNT(*) AS files,'
            . " SUM(CASE WHEN {$st} = 'ready' THEN 1 ELSE 0 END) AS ready,"
            . " SUM(CASE WHEN {$st} = 'empty' THEN 1 ELSE 0 END) AS empty,"
            . " SUM(CASE WHEN {$st} = 'discarded' THEN 1 ELSE 0 END) AS discarded,"
            . " SUM(CASE WHEN {$st} = 'missing' THEN 1 ELSE 0 END) AS missing,"
            . " COALESCE(SUM(CASE WHEN {$st} = 'ready' THEN {$bytes} ELSE 0 END), 0) AS bytes_ready,"
            . " COALESCE(SUM(CASE WHEN {$st} = 'ready' AND {$loc} IN ('local', 'local_and_cloud') THEN {$bytes} ELSE 0 END), 0) AS bytes_local,"
            . " COALESCE(SUM(CASE WHEN {$st} = 'ready' AND {$loc} IN ('cloud', 'local_and_cloud') THEN {$bytes} ELSE 0 END), 0) AS bytes_cloud"
            . ' FROM ' . $this->qi('recordings_items')
            . ' WHERE ' . implode(' AND ', $clauses),
            $params,
        ) ?? [];

        return [
            'files' => (int) ($row['files'] ?? 0),
            'ready' => (int) ($row['ready'] ?? 0),
            'empty' => (int) ($row['empty'] ?? 0),
            'discarded' => (int) ($row['discarded'] ?? 0),
            'missing' => (int) ($row['missing'] ?? 0),
            'bytes_ready' => (int) ($row['bytes_ready'] ?? 0),
            'bytes_local' => (int) ($row['bytes_local'] ?? 0),
            'bytes_cloud' => (int) ($row['bytes_cloud'] ?? 0),
        ];
    }

    private function bucketExpr(string $col, bool $hourly): string
    {
        if ($this->connection->driver() === 'sqlite') {
            return $hourly
                ? "strftime('%Y-%m-%d %H:00', {$col})"
                : "strftime('%Y-%m-%d', {$col})";
        }

        return $hourly
            ? "DATE_FORMAT({$col}, '%Y-%m-%d %H:00')"
            : "DATE_FORMAT({$col}, '%Y-%m-%d')";
    }

    /**
     * @param list<array<string, mixed>> $volume
     * @return list<array<string, mixed>>
     */
    private function fillVolumeBuckets(array $volume, string $from, string $to, bool $hourly): array
    {
        $start = strtotime($from);
        $end = strtotime($to);
        if ($start === false || $end === false || $end < $start) {
            return $volume;
        }
        $by = [];
        foreach ($volume as $row) {
            $key = (string) ($row['bucket'] ?? '');
            if ($key !== '') {
                $by[$key] = $row;
            }
        }
        $empty = static function (string $bucket): array {
            return [
                'bucket' => $bucket,
                'recordings' => 0,
                'inbound' => 0,
                'outbound' => 0,
                'internal' => 0,
                'bytes' => 0,
            ];
        };
        $out = [];
        if ($hourly) {
            $t = $start - ($start % 3600);
            $guard = 0;
            while ($t <= $end && $guard < 48) {
                $bucket = date('Y-m-d H:00', $t);
                $out[] = $by[$bucket] ?? $empty($bucket);
                $t += 3600;
                ++$guard;
            }

            return $out !== [] ? $out : $volume;
        }
        $day = strtotime(date('Y-m-d', $start));
        $last = strtotime(date('Y-m-d', $end));
        $guard = 0;
        if ($day === false || $last === false) {
            return $volume;
        }
        while ($day <= $last && $guard < 93) {
            $bucket = date('Y-m-d', $day);
            $out[] = $by[$bucket] ?? $empty($bucket);
            $next = strtotime('+1 day', $day);
            if ($next === false) {
                break;
            }
            $day = $next;
            ++$guard;
        }

        return $out !== [] ? $out : $volume;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function summaryCacheKey(TenantContext $ctx, array $query): string
    {
        $parts = [
            'from' => trim((string) ($query['from'] ?? '')),
            'to' => trim((string) ($query['to'] ?? '')),
            'direction' => strtolower(trim((string) ($query['direction'] ?? ''))),
            'disposition' => strtoupper(trim((string) ($query['disposition'] ?? ''))),
            'did' => trim((string) ($query['did'] ?? '')),
            'q' => trim((string) ($query['q'] ?? '')),
            'min_seconds' => (string) ((int) ($query['min_seconds'] ?? 0)),
            'queue' => trim((string) ($query['queue'] ?? '')),
            'location' => strtolower(trim((string) ($query['location'] ?? ''))),
            'own' => $this->portalOwnOnly() ? 'p' : 'a',
        ];
        $ver = $this->cacheVersion($ctx->tenantId());

        return 'captain:recordings:glance:' . $ctx->tenantId() . ':' . $ver . ':' . md5((string) json_encode($parts));
    }

    private function cacheVersion(string $tenantId): int
    {
        $r = $this->redisClient();
        if ($r === null) {
            return 0;
        }
        try {
            $v = $r->get('captain:recordings:ver:' . $tenantId);

            return $v !== false && $v !== null ? (int) $v : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function bumpCache(string $tenantId): void
    {
        $r = $this->redisClient();
        if ($r === null) {
            return;
        }
        try {
            $key = 'captain:recordings:ver:' . $tenantId;
            $r->incr($key);
            $r->expire($key, 86400 * 7);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed>|null */
    private function cacheGet(string $key): ?array
    {
        $r = $this->redisClient();
        if ($r === null) {
            return null;
        }
        try {
            $raw = $r->get($key);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private function cacheSet(string $key, array $payload, int $ttl): void
    {
        $r = $this->redisClient();
        if ($r === null) {
            return;
        }
        try {
            $json = json_encode($payload);
            if (!is_string($json)) {
                return;
            }
            $r->set($key, $json, ['ex' => $ttl]);
        } catch (\Throwable) {
        }
    }

    private function redisClient(): ?object
    {
        if ($this->redisTried) {
            return is_object($this->redis) ? $this->redis : null;
        }
        $this->redisTried = true;
        if (!class_exists(\Redis::class)) {
            return null;
        }
        $url = (string) (getenv('REDIS_URL') ?: ($_ENV['REDIS_URL'] ?? 'redis://127.0.0.1:6379'));
        if ($url === '') {
            return null;
        }
        try {
            $parts = parse_url($url);
            if ($parts === false) {
                return null;
            }
            $r = new \Redis();
            $host = is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1';
            $port = (int) ($parts['port'] ?? 6379);
            if (!$r->connect($host, $port, 0.4)) {
                return null;
            }
            if (isset($parts['pass']) && is_string($parts['pass']) && $parts['pass'] !== '') {
                $r->auth($parts['pass']);
            }
            if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
                $r->select((int) ltrim($parts['path'], '/'));
            }
            $this->redis = $r;

            return $r;
        } catch (\Throwable) {
            $this->redis = null;

            return null;
        }
    }
}
