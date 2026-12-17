<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ListPage;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;

final class MessageService
{
    /** Mailbox folders (Asterisk New/Old/Work/Family/Friends). `archived` is stored as `old`. */
    public const FOLDERS = ['inbox', 'old', 'work', 'family', 'friends'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly MailboxService $mailboxes,
        private readonly VoicemailAccess $access,
        private readonly VoicemailStorage $storage,
        private readonly TenantLookup $tenants,
        private readonly AmiClient $ami,
        private readonly PhoneMailbox $phone,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $mailboxId = null, string $folder = 'inbox', bool $ownOnly = false): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $ownOnly = $ownOnly || $this->access->ownMailboxOnly();
        if ($ownOnly) {
            $mailboxId = null;
        }
        $ctx = $this->current->requireTenant();
        $folder = self::normalizeFolder($folder);
        $out = [];
        foreach ($this->factory->tenant('vm_messages', $ctx)->all() as $row) {
            if ($row['deleted_at'] !== null && $row['deleted_at'] !== '') {
                continue;
            }
            if (self::normalizeFolder((string) ($row['folder'] ?? '')) !== $folder) {
                continue;
            }
            if ($mailboxId !== null && $mailboxId !== '' && (string) $row['mailbox_id'] !== $mailboxId) {
                continue;
            }
            try {
                $mb = $this->mailboxes->requireMailbox((string) $row['mailbox_id']);
            } catch (NotFoundException) {
                continue;
            }
            if (!$this->access->canAccessMailbox($mb, $ownOnly)) {
                continue;
            }
            $out[] = $this->publicRow($row, $mb);
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['received_at'], (string) $a['received_at']));

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        [$row, $mb] = $this->requireMessage($id);

        return $this->publicRow($row, $mb);
    }

    /**
     * @return array<string, int>
     */
    public function folderCounts(?string $mailboxId = null, bool $ownOnly = false): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $ctx = $this->current->requireTenant();
        $query = ['folder' => 'all'];
        if ($mailboxId !== null && $mailboxId !== '' && !($ownOnly || $this->access->ownMailboxOnly())) {
            $query['mailbox_id'] = $mailboxId;
        }

        return $this->folderCountsSql($ctx, $query);
    }

    /**
     * Paginated mailbox messages for the current surface (own mailbox on portal).
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function page(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $ctx = $this->current->requireTenant();
        if (!isset($query['folder']) || trim((string) $query['folder']) === '') {
            $query['folder'] = 'inbox';
        }
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        [$fromSql, $where, $params] = $this->reportFromWhere($ctx, $query);
        $count = $this->connection->selectOne('SELECT COUNT(*) AS n' . $fromSql . $where, $params);
        $total = (int) ($count['n'] ?? 0);
        $sql = 'SELECT m.*, b.' . $this->qi('extension_id') . ' AS mailbox_extension_id,'
            . ' e.' . $this->qi('number') . ' AS extension_number, e.' . $this->qi('display_name') . ' AS extension_name'
            . $fromSql . $where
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
            'messages' => $items,
            'folders' => $this->folderCountsSql($ctx, ['folder' => 'all']),
            'total' => $totals['total'],
            'page' => $window['page'],
            'per_page' => $perPage,
            'page_count' => $totals['page_count'],
            'has_more' => $slice['has_more'],
        ];
    }

    /**
     * Tenant-wide (or own-mailbox) paginated report. Portal is rejected.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function report(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $this->assertReportSurface();
        $ctx = $this->current->requireTenant();
        $perPage = ListPage::perPage($query['per_page'] ?? 25);
        $window = ListPage::window(ListPage::page($query['page'] ?? 1), $perPage);
        $includeTotal = ListPage::flag($query['include_total'] ?? true);
        [$fromSql, $where, $params] = $this->reportFromWhere($ctx, $query);
        $total = null;
        if ($includeTotal) {
            $count = $this->connection->selectOne('SELECT COUNT(*) AS n' . $fromSql . $where, $params);
            $total = (int) ($count['n'] ?? 0);
        }
        $sql = 'SELECT m.*, b.' . $this->qi('extension_id') . ' AS mailbox_extension_id,'
            . ' e.' . $this->qi('number') . ' AS extension_number, e.' . $this->qi('display_name') . ' AS extension_name'
            . $fromSql . $where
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
     * Glance usage for the current filters. Never walks the spool.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function summary(array $query): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $this->assertReportSurface();
        $ctx = $this->current->requireTenant();
        [$fromSql, $where, $params] = $this->reportFromWhere($ctx, $query);
        $kpi = $this->connection->selectOne(
            'SELECT COUNT(*) AS messages,'
            . ' COALESCE(SUM(m.' . $this->qi('bytes') . '), 0) AS bytes,'
            . ' COALESCE(SUM(m.' . $this->qi('duration_ms') . '), 0) AS duration_ms,'
            . ' COUNT(DISTINCT m.' . $this->qi('mailbox_id') . ') AS mailboxes,'
            . ' SUM(CASE WHEN m.' . $this->qi('folder') . " = 'inbox' THEN 1 ELSE 0 END) AS folder_inbox,"
            . ' SUM(CASE WHEN m.' . $this->qi('folder') . " = 'old' THEN 1 ELSE 0 END) AS folder_old,"
            . ' SUM(CASE WHEN m.' . $this->qi('email_status') . " = 'failed' THEN 1 ELSE 0 END) AS email_failed"
            . $fromSql . $where,
            $params,
        ) ?? [];
        $folders = [];
        foreach ($this->connection->select(
            'SELECT m.' . $this->qi('folder') . ' AS folder, COUNT(*) AS messages'
            . $fromSql . $where
            . ' GROUP BY m.' . $this->qi('folder'),
            $params,
        ) as $row) {
            $folders[] = [
                'key' => self::normalizeFolder((string) ($row['folder'] ?? 'inbox')),
                'messages' => (int) ($row['messages'] ?? 0),
            ];
        }
        $used = $this->connection->selectOne(
            'SELECT COALESCE(SUM(' . $this->qi('bytes_used') . '), 0) AS n FROM ' . $this->qi('vm_mailboxes')
            . ' WHERE ' . $this->qi('tenant_id') . ' = ?',
            [$ctx->tenantId()],
        );

        return [
            'storage' => [
                'bytes' => (int) ($used['n'] ?? 0),
                'max_bytes' => $this->tenantMaxBytes(),
                'mailboxes' => $this->mailboxCount($ctx, []),
            ],
            'window' => [
                'messages' => (int) ($kpi['messages'] ?? 0),
                'bytes' => (int) ($kpi['bytes'] ?? 0),
                'duration_ms' => (int) ($kpi['duration_ms'] ?? 0),
                'mailboxes' => (int) ($kpi['mailboxes'] ?? 0),
                'new' => (int) ($kpi['folder_inbox'] ?? 0),
                'old' => (int) ($kpi['folder_old'] ?? 0),
                'email_failed' => (int) ($kpi['email_failed'] ?? 0),
            ],
            'folders' => $folders,
            'mailboxes' => [],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{filename: string, content_type: string, body: string}
     */
    public function export(array $query): array
    {
        $page = $this->report(array_merge($query, ['page' => 1, 'per_page' => 100, 'include_total' => false]));
        $headers = ['id', 'received_at', 'mailbox', 'extension_name', 'caller_id', 'caller_name', 'folder', 'duration_ms', 'bytes', 'email_status'];
        $lines = [implode(',', $headers)];
        foreach ($page['items'] as $item) {
            $lines[] = implode(',', [
                $this->csv((string) ($item['id'] ?? '')),
                $this->csv((string) ($item['received_at'] ?? '')),
                $this->csv((string) ($item['extension_number'] ?? '')),
                $this->csv((string) ($item['extension_name'] ?? '')),
                $this->csv((string) ($item['caller_id'] ?? '')),
                $this->csv((string) ($item['caller_name'] ?? '')),
                $this->csv((string) ($item['folder'] ?? '')),
                $this->csv((string) ($item['duration_ms'] ?? 0)),
                $this->csv((string) ($item['bytes'] ?? 0)),
                $this->csv((string) ($item['email_status'] ?? '')),
            ]);
        }
        $stamp = (new \DateTimeImmutable('now'))->format('Ymd_His');

        return [
            'filename' => 'voicemail_' . $stamp . '.csv',
            'content_type' => 'text/csv; charset=UTF-8',
            'body' => implode("\n", $lines) . "\n",
        ];
    }

    public function markRead(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.write');
        [$row, $mb] = $this->requireMessage($id);
        $this->access->assertMessageWrite($mb);
        $folder = self::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
        if ($folder === 'inbox') {
            return $this->move($id, 'old');
        }
        if ($row['read_at'] === null || $row['read_at'] === '') {
            $this->factory->tenant('vm_messages', $this->current->requireTenant())->update($id, [
                'read_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }

        return $this->get($id);
    }

    public function markUnread(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.write');
        [$row, $mb] = $this->requireMessage($id);
        $this->access->assertMessageWrite($mb);
        $folder = self::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
        if ($folder === 'old') {
            return $this->move($id, 'inbox');
        }
        if ($row['read_at'] !== null && $row['read_at'] !== '') {
            $this->factory->tenant('vm_messages', $this->current->requireTenant())->update($id, [
                'read_at' => null,
            ]);
        }

        return $this->get($id);
    }

    public function archive(string $id): array
    {
        return $this->move($id, 'old');
    }

    public function unarchive(string $id): array
    {
        return $this->move($id, 'inbox');
    }

    public function move(string $id, string $folder): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.write');
        [$row, $mb] = $this->requireMessage($id);
        $this->access->assertMessageWrite($mb);
        $raw = strtolower(trim($folder));
        if ($raw === 'archived') {
            $raw = 'old';
        }
        if ($raw === 'new') {
            $raw = 'inbox';
        }
        if (!in_array($raw, self::FOLDERS, true)) {
            throw new ValidationException(['folder' => ['invalid']]);
        }
        $next = $raw;
        $prev = self::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
        $patch = ['folder' => $next];
        if ($next !== 'inbox' && ($row['read_at'] === null || $row['read_at'] === '')) {
            $patch['read_at'] = gmdate('Y-m-d H:i:s');
        }
        if ($next === 'inbox') {
            $patch['read_at'] = null;
        }
        $this->factory->tenant('vm_messages', $this->current->requireTenant())->update($id, $patch);
        if ($prev !== $next) {
            $this->syncAsteriskFolder($row, $mb, $prev, $next);
        }

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.write');
        [$row, $mb] = $this->requireMessage($id);
        $this->access->assertMessageWrite($mb);
        $ctx = $this->current->requireTenant();
        $this->factory->tenant('vm_messages', $ctx)->update($id, [
            'deleted_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $bytes = (int) ($row['bytes'] ?? 0);
        if ($bytes > 0) {
            $used = max(0, (int) ($mb['bytes_used'] ?? 0) - $bytes);
            $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $mb['id'], [
                'bytes_used' => $used,
            ]);
        }
        // When this does not work now, the purge job tries again.
        $this->phone->remove($ctx, $row);
    }

    /**
     * @param list<mixed> $ids
     */
    public function deleteMany(array $ids): int
    {
        $n = 0;
        // One phone system login for all of them.
        $this->ami->runBatch(function () use ($ids, &$n): void {
            $n = $this->eachId($ids, function (string $id): void {
                $this->delete($id);
            });
        });

        return $n;
    }

    /**
     * @param list<mixed> $ids
     */
    public function markReadMany(array $ids): int
    {
        return $this->eachId($ids, function (string $id): void {
            $this->markRead($id);
        });
    }

    /**
     * @param list<mixed> $ids
     */
    public function markUnreadMany(array $ids): int
    {
        return $this->eachId($ids, function (string $id): void {
            $this->markUnread($id);
        });
    }

    /**
     * @param list<mixed> $ids
     */
    public function moveMany(array $ids, string $folder): int
    {
        return $this->eachId($ids, function (string $id) use ($folder): void {
            $this->move($id, $folder);
        });
    }

    /**
     * @param list<mixed> $ids
     * @param callable(string):void $fn
     */
    private function eachId(array $ids, callable $fn): int
    {
        $n = 0;
        $seen = [];
        foreach ($ids as $raw) {
            $id = trim((string) $raw);
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (count($seen) > ListPage::PER_PAGE_MAX) {
                break;
            }
            try {
                $fn($id);
                ++$n;
            } catch (NotFoundException | AccessDeniedException) {
                continue;
            }
        }

        return $n;
    }

    /**
     * @return array{path: string, filename: string, mime: string}
     */
    public function audio(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        [$row, $mb] = $this->requireMessage($id);
        $tenantId = $this->current->requireTenant()->tenantId();
        $path = $this->storage->absolutePath($tenantId, (string) $row['audio_relpath']);
        if (!is_file($path)) {
            throw new NotFoundException('Audio not found');
        }

        return [
            'path' => $path,
            'filename' => basename($path),
            'mime' => 'audio/wav',
        ];
    }

    /**
     * @return array{mailboxes: list<array<string, mixed>>, tenant_bytes: int, tenant_messages: int}
     */
    public function usage(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');
        $boxes = [];
        $tenantBytes = 0;
        $tenantMessages = 0;
        foreach ($this->mailboxes->list() as $mb) {
            $count = 0;
            foreach (self::FOLDERS as $folder) {
                foreach ($this->list((string) $mb['id'], $folder) as $_) {
                    ++$count;
                }
            }
            $boxes[] = [
                ...$mb,
                'message_count' => $count,
            ];
            $tenantBytes += (int) ($mb['bytes_used'] ?? 0);
            $tenantMessages += $count;
        }

        return [
            'mailboxes' => $boxes,
            'tenant_bytes' => $tenantBytes,
            'tenant_messages' => $tenantMessages,
            'tenant_max_bytes' => $this->tenantMaxBytes(),
        ];
    }

    private function tenantMaxBytes(): int
    {
        $ctx = $this->current->requireTenant();
        $license = $this->tenants->license($ctx->tenantId());
        $mb = max(1, (int) ($license['voicemail_max_mb'] ?? TenantSip::DEFAULT_VOICEMAIL_MAX_MB));

        return $mb * 1024 * 1024;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function requireMessage(string $id): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('vm_messages', $ctx)->find($id);
        if ($row === null || ($row['deleted_at'] !== null && $row['deleted_at'] !== '')) {
            throw new NotFoundException('Message not found');
        }
        $mb = $this->mailboxes->requireMailbox((string) $row['mailbox_id']);

        return [$row, $mb];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicReportRow(array $row): array
    {
        $mailbox = [
            'id' => $row['mailbox_id'] ?? '',
            'extension_id' => $row['mailbox_extension_id'] ?? $row['extension_id'] ?? '',
        ];
        $ext = [
            'number' => $row['extension_number'] ?? null,
            'display_name' => $row['extension_name'] ?? null,
        ];

        return $this->publicRow($row, $mailbox, $ext);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $mailbox
     * @param array<string, mixed>|null $ext
     * @return array<string, mixed>
     */
    private function publicRow(array $row, array $mailbox, ?array $ext = null): array
    {
        $ctx = $this->current->requireTenant();
        if ($ext === null) {
            $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $mailbox['extension_id']);
        }

        return [
            'id' => $row['id'],
            'mailbox_id' => $row['mailbox_id'],
            'extension_id' => $mailbox['extension_id'],
            'extension_number' => $ext['number'] ?? null,
            'extension_name' => $ext['display_name'] ?? null,
            'caller_id' => $row['caller_id'] ?? '',
            'caller_name' => $row['caller_name'] ?? '',
            'duration_ms' => (int) ($row['duration_ms'] ?? 0),
            'folder' => self::normalizeFolder((string) ($row['folder'] ?? 'inbox')),
            'read_at' => $row['read_at'] ?? null,
            'is_new' => ($row['read_at'] ?? null) === null || $row['read_at'] === '',
            'bytes' => (int) ($row['bytes'] ?? 0),
            'email_status' => $row['email_status'] ?? 'skipped',
            'email_last_error' => $row['email_last_error'] ?? null,
            'emailed_at' => $row['emailed_at'] ?? null,
            'transcript_status' => $row['transcript_status'] ?? 'none',
            'received_at' => $row['received_at'] ?? null,
            'audio_url' => '/api/v1/voicemail/messages/' . $row['id'] . '/audio',
        ];
    }

    private function assertReportSurface(): void
    {
        if ($this->access->ownMailboxOnly()) {
            throw new AccessDeniedException('voicemail.admin');
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: string, 1: string, 2: list<mixed>}
     */
    private function reportFromWhere(TenantContext $ctx, array $query): array
    {
        $from = ' FROM ' . $this->qi('vm_messages') . ' m'
            . ' INNER JOIN ' . $this->qi('vm_mailboxes') . ' b ON b.' . $this->qi('tenant_id') . ' = m.' . $this->qi('tenant_id')
            . ' AND b.' . $this->qi('id') . ' = m.' . $this->qi('mailbox_id')
            . ' LEFT JOIN ' . $this->qi('extensions_extensions') . ' e ON e.' . $this->qi('tenant_id') . ' = m.' . $this->qi('tenant_id')
            . ' AND e.' . $this->qi('id') . ' = b.' . $this->qi('extension_id');
        $clauses = [
            'm.' . $this->qi('tenant_id') . ' = ?',
            '(m.' . $this->qi('deleted_at') . ' IS NULL OR m.' . $this->qi('deleted_at') . " = '')",
        ];
        $params = [$ctx->tenantId()];
        $allowed = $this->allowedMailboxIds();
        if ($allowed !== null) {
            if ($allowed === []) {
                $clauses[] = '1 = 0';
            } else {
                $ph = implode(',', array_fill(0, count($allowed), '?'));
                $clauses[] = 'm.' . $this->qi('mailbox_id') . ' IN (' . $ph . ')';
                foreach ($allowed as $id) {
                    $params[] = $id;
                }
            }
        }
        $mailbox = trim((string) ($query['mailbox'] ?? $query['mailbox_id'] ?? $query['extension'] ?? ''));
        if ($mailbox !== '') {
            if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $mailbox) === 1) {
                $clauses[] = 'm.' . $this->qi('mailbox_id') . ' = ?';
                $params[] = $mailbox;
            } else {
                $clauses[] = 'e.' . $this->qi('number') . ' LIKE ?';
                $params[] = str_replace(['%', '_'], ['\\%', '\\_'], $mailbox) . '%';
            }
        }
        $folder = strtolower(trim((string) ($query['folder'] ?? 'all')));
        if ($folder !== '' && $folder !== 'all') {
            $clauses[] = 'm.' . $this->qi('folder') . ' = ?';
            $params[] = self::normalizeFolder($folder);
        }
        $fromAt = $this->stamp((string) ($query['from'] ?? ''));
        if ($fromAt !== '') {
            $clauses[] = 'm.' . $this->qi('received_at') . ' >= ?';
            $params[] = $fromAt;
        }
        $toAt = $this->stamp((string) ($query['to'] ?? ''));
        if ($toAt !== '') {
            $clauses[] = 'm.' . $this->qi('received_at') . ' <= ?';
            $params[] = $toAt;
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $clauses[] = '(m.' . $this->qi('caller_id') . ' LIKE ? OR m.' . $this->qi('caller_name') . ' LIKE ?'
                . ' OR e.' . $this->qi('number') . ' LIKE ? OR e.' . $this->qi('display_name') . ' LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $minSec = (int) ($query['min_seconds'] ?? 0);
        if ($minSec > 0) {
            $clauses[] = 'm.' . $this->qi('duration_ms') . ' >= ?';
            $params[] = $minSec * 1000;
        }
        $email = strtolower(trim((string) ($query['email_status'] ?? '')));
        if ($email !== '') {
            $clauses[] = 'm.' . $this->qi('email_status') . ' = ?';
            $params[] = $email;
        }

        return [$from, ' WHERE ' . implode(' AND ', $clauses), $params];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function reportOrder(array $query): string
    {
        $sort = strtolower(trim((string) ($query['sort'] ?? 'when')));
        $col = match ($sort) {
            'len', 'length', 'duration', 'duration_ms' => 'duration_ms',
            'size', 'bytes' => 'bytes',
            default => 'received_at',
        };
        $dir = strtolower(trim((string) ($query['dir'] ?? $query['order'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';

        return ' ORDER BY m.' . $this->qi($col) . ' ' . $dir . ', m.' . $this->qi('id') . ' ' . $dir;
    }

    /**
     * @return list<string>|null null = every mailbox in the tenant
     */
    private function allowedMailboxIds(): ?array
    {
        if ($this->access->isAdmin() && !$this->access->ownMailboxOnly()) {
            return null;
        }
        $ids = [];
        foreach ($this->factory->tenant('vm_mailboxes', $this->current->requireTenant())->all() as $row) {
            if ($this->access->canAccessMailbox($row, $this->access->ownMailboxOnly())) {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, int>
     */
    private function folderCountsSql(TenantContext $ctx, array $query): array
    {
        $counts = array_fill_keys(self::FOLDERS, 0);
        $query['folder'] = 'all';
        [$fromSql, $where, $params] = $this->reportFromWhere($ctx, $query);
        foreach ($this->connection->select(
            'SELECT m.' . $this->qi('folder') . ' AS folder, COUNT(*) AS n'
            . $fromSql . $where
            . ' GROUP BY m.' . $this->qi('folder'),
            $params,
        ) as $row) {
            $folder = self::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
            if (isset($counts[$folder])) {
                $counts[$folder] = (int) ($row['n'] ?? 0);
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function mailboxCount(TenantContext $ctx, array $query): int
    {
        $clauses = [$this->qi('tenant_id') . ' = ?'];
        $params = [$ctx->tenantId()];
        $allowed = $this->allowedMailboxIds();
        if ($allowed !== null) {
            if ($allowed === []) {
                return 0;
            }
            $ph = implode(',', array_fill(0, count($allowed), '?'));
            $clauses[] = $this->qi('id') . ' IN (' . $ph . ')';
            foreach ($allowed as $id) {
                $params[] = $id;
            }
        }
        $picked = trim((string) ($query['mailbox'] ?? $query['mailbox_id'] ?? ''));
        if ($picked !== '') {
            $clauses[] = $this->qi('id') . ' = ?';
            $params[] = $picked;
        }
        $row = $this->connection->selectOne(
            'SELECT COUNT(*) AS n FROM ' . $this->qi('vm_mailboxes') . ' WHERE ' . implode(' AND ', $clauses),
            $params,
        );

        return (int) ($row['n'] ?? 0);
    }

    private function stamp(string $raw): string
    {
        $raw = trim(str_replace('T', ' ', $raw));
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return $raw . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw) === 1) {
            return $raw . ':00';
        }

        return $raw;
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

    public static function normalizeFolder(string $folder): string
    {
        $raw = strtolower(trim($folder));
        if ($raw === 'archived' || $raw === 'old') {
            return 'old';
        }
        if ($raw === 'new' || $raw === '') {
            return 'inbox';
        }
        if (in_array($raw, self::FOLDERS, true)) {
            return $raw;
        }

        return 'inbox';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $mailbox
     */
    private function syncAsteriskFolder(array $row, array $mailbox, string $from, string $to): void
    {
        // Best-effort only: never fail mark-heard / move if Asterisk spool is unreachable
        // (PHP-FPM open_basedir historically omitted /var/spool/asterisk).
        try {
            $msg = trim((string) ($row['asterisk_msg'] ?? ''));
            if ($msg === '') {
                return;
            }
            $ctx = $this->current->requireTenant();
            $slug = $this->tenants->slug($ctx->tenantId());
            if ($slug === null || $slug === '') {
                return;
            }
            $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) ($mailbox['extension_id'] ?? ''));
            $number = is_array($ext) ? trim((string) ($ext['number'] ?? '')) : '';
            if ($number === '') {
                return;
            }
            try {
                $this->storage->moveAsteriskMessage($slug, $number, $msg, $from, $to);
            } catch (\Throwable) {
            }
            $fromName = VoicemailStorage::ASTERISK_FOLDERS[self::normalizeFolder($from)] ?? 'INBOX';
            $toName = VoicemailStorage::ASTERISK_FOLDERS[self::normalizeFolder($to)] ?? 'Old';
            // Asterisk accepts msgNNNN or the stable msg_id from the .txt - pass the stored token.
            $this->ami->moveVoicemail($number, $this->storage->asteriskContext($slug), $fromName, $msg, $toName);
        } catch (\Throwable) {
        }
    }
}
