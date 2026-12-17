<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventPublisher;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\TranscriptionRequest;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;

final class VoicemailIngestService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly MailboxService $mailboxes,
        private readonly VoicemailStorage $storage,
        private readonly EmailSendService $email,
        private readonly ExtensionLookup $extensions,
        private readonly TenantLookup $tenants,
        private readonly DomainEventPublisher $events,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly NotificationCenter $notifications,
        private readonly PresenceBus $presence,
        private readonly AppLogger $log,
        private readonly TranscriptionRequest $transcription,
        private readonly PhoneMailbox $phone,
    ) {
    }

    /**
     * HTTP ingest (tests / manual sync).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function ingest(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.admin');
        $ctx = $this->current->requireTenant();
        $mailboxId = trim((string) ($payload['mailbox_id'] ?? ''));
        $mb = $this->mailboxes->requireMailbox($mailboxId, true);
        if ((int) ($mb['enabled'] ?? 0) !== 1) {
            throw new ValidationException(['mailbox_id' => ['disabled']]);
        }

        return $this->ingestInto($ctx, $mb, $payload);
    }

    /**
     * Primary path after AMI MessageWaiting: scan mailbox folders (INBOX + Old + …).
     *
     * @return array{scanned: int, ingested: int}
     */
    public function scanMailbox(string $tenantId, string $number): array
    {
        $ctx = TenantContext::forTenant($tenantId);
        $slug = $this->tenants->slug($tenantId);
        if ($slug === null || $slug === '') {
            return ['scanned' => 0, 'ingested' => 0];
        }
        $mb = $this->findEnabledMailboxByNumber($ctx, $tenantId, $number);
        if ($mb === null) {
            return ['scanned' => 0, 'ingested' => 0];
        }

        return $this->scanSpool($ctx, $mb, $slug, $number);
    }

    /**
     * Reconcile / catch-up only - prefer AMI MessageWaiting for live deposits.
     *
     * @return array{scanned: int, ingested: int}
     */
    public function scanAll(): array
    {
        $scanned = 0;
        $ingested = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $slug = (string) $tenant['slug'];
            foreach ($this->factory->tenant('vm_mailboxes', $ctx)->where(['enabled' => 1]) as $mb) {
                $ext = $this->extensionForMailbox($ctx, (string) $tenant['id'], $mb);
                if ($ext === null) {
                    continue;
                }
                $result = $this->scanSpool($ctx, $mb, $slug, (string) $ext['number']);
                $scanned += $result['scanned'];
                $ingested += $result['ingested'];
            }
        }

        return ['scanned' => $scanned, 'ingested' => $ingested];
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array{scanned: int, ingested: int}
     */
    private function scanSpool(TenantContext $ctx, array $mailbox, string $slug, string $number): array
    {
        $scanned = 0;
        $ingested = 0;
        $root = $this->storage->asteriskSpoolMailbox($slug, $number);
        if (!is_dir($root)) {
            return ['scanned' => 0, 'ingested' => 0];
        }
        $folders = VoicemailStorage::ASTERISK_FOLDERS;
        $folders['urgent'] = 'Urgent';
        foreach ($folders as $key => $name) {
            $logical = $key === 'urgent' ? 'inbox' : $key;
            $dir = $root . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/msg*.txt') ?: [] as $txt) {
                ++$scanned;
                $base = preg_replace('/\.txt$/', '', basename($txt)) ?? '';
                $meta = $this->parseAsteriskTxt($txt);
                $msgId = trim((string) ($meta['msg_id'] ?? ''));
                $existing = $this->existingByAsteriskMsg(
                    $ctx,
                    (string) $mailbox['id'],
                    $msgId,
                    $base,
                    (int) ($meta['duration'] ?? 0),
                    (string) ($meta['callerid'] ?? ''),
                    $logical,
                    (int) ($meta['origtime'] ?? 0),
                    $dir,
                );
                if ($existing !== null) {
                    $existFolder = MessageService::normalizeFolder((string) ($existing['folder'] ?? 'inbox'));
                    if ($existFolder === $logical) {
                        $token = $msgId !== '' ? $msgId : $base;
                        $this->rememberAsteriskMsg($ctx, $existing, $token);
                    } elseif ($logical === 'inbox' && $existFolder !== 'inbox' && $base !== '') {
                        // Heard in DB but file still in INBOX - move leftover so MWI does not re-count it.
                        try {
                            $this->storage->moveAsteriskMessage($slug, $number, $base, 'inbox', $existFolder);
                        } catch (\Throwable) {
                        }
                    }
                    $this->reconcileFolder($ctx, $existing, $logical);
                    continue;
                }
                $deleted = $this->deletedMessage($ctx, (string) $mailbox['id'], $msgId, $meta);
                if ($deleted !== null) {
                    $this->phone->remove($ctx, $deleted);
                    continue;
                }
                $wav = $this->findAudio($dir, $base);
                if ($wav === null) {
                    continue;
                }
                $origtime = (int) ($meta['origtime'] ?? 0);
                $this->ingestInto($ctx, $mailbox, [
                    'caller_id' => $meta['callerid'] ?? '',
                    'caller_name' => $meta['callerid_name'] ?? '',
                    'duration_ms' => ((int) ($meta['duration'] ?? 0)) * 1000,
                    // Prefer stable Asterisk msg_id so filename recycle / leftover INBOX cannot double-count.
                    'asterisk_msg' => $msgId !== '' ? $msgId : $base,
                    'source_path' => $wav,
                    'folder' => $logical,
                    'received_at' => $origtime > 0 ? gmdate('Y-m-d H:i:s', $origtime) : gmdate('Y-m-d H:i:s'),
                ]);
                ++$ingested;
            }
        }

        return ['scanned' => $scanned, 'ingested' => $ingested];
    }

    /**
     * @param array<string, mixed> $mailbox
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function ingestInto(TenantContext $ctx, array $mailbox, array $payload): array
    {
        $tenantId = $ctx->tenantId();
        $extensionId = (string) $mailbox['extension_id'];
        $maxBytes = (int) ($mailbox['max_storage_bytes'] ?? 0);
        $used = (int) ($mailbox['bytes_used'] ?? 0);
        $maxMsgsCount = (int) ($mailbox['max_messages'] ?? 100);
        $tenantCap = $this->tenantStorageCapBytes($tenantId);
        $tenantUsed = $this->tenantBytesUsed($ctx);
        $live = 0;
        foreach ($this->factory->tenant('vm_messages', $ctx)->where(['mailbox_id' => (string) $mailbox['id']]) as $row) {
            if ($row['deleted_at'] === null || $row['deleted_at'] === '') {
                ++$live;
            }
        }
        if ($maxMsgsCount > 0 && $live >= $maxMsgsCount) {
            throw new ValidationException(['mailbox' => ['full_messages']]);
        }

        $messageId = Ulid::generate();
        $dir = $this->storage->ensureMessagesDir($tenantId, $extensionId);
        $destRel = $extensionId . '/messages/' . $messageId . '.wav';
        $destAbs = $dir . '/' . $messageId . '.wav';

        if (!empty($payload['audio_base64'])) {
            $bin = base64_decode((string) $payload['audio_base64'], true);
            if ($bin === false || $bin === '') {
                throw new ValidationException(['audio_base64' => ['invalid']]);
            }
            if (file_put_contents($destAbs, $bin) === false) {
                throw new \RuntimeException('Failed to write voicemail audio');
            }
        } elseif (!empty($payload['source_path']) && is_file((string) $payload['source_path'])) {
            if (!copy((string) $payload['source_path'], $destAbs)) {
                throw new \RuntimeException('Failed to copy voicemail audio');
            }
        } else {
            if (file_put_contents($destAbs, 'RIFF') === false) {
                throw new \RuntimeException('Failed to write voicemail placeholder');
            }
        }

        $bytes = (int) filesize($destAbs);
        if ($maxBytes > 0 && ($used + $bytes) > $maxBytes) {
            @unlink($destAbs);
            throw new ValidationException(['mailbox' => ['full_storage']]);
        }
        if ($tenantCap > 0 && ($tenantUsed + $bytes) > $tenantCap) {
            @unlink($destAbs);
            throw new ValidationException(['mailbox' => ['full_tenant_storage']]);
        }

        $emailMode = (string) ($mailbox['email_mode'] ?? 'off');
        $emailStatus = $emailMode === 'off' ? 'skipped' : 'pending';
        $now = gmdate('Y-m-d H:i:s');
        $folder = MessageService::normalizeFolder((string) ($payload['folder'] ?? 'inbox'));
        $id = $this->factory->tenant('vm_messages', $ctx)->insert([
            'id' => $messageId,
            'mailbox_id' => (string) $mailbox['id'],
            'caller_id' => substr(trim((string) ($payload['caller_id'] ?? '')), 0, 64),
            'caller_name' => substr(trim((string) ($payload['caller_name'] ?? '')), 0, 128),
            'duration_ms' => max(0, (int) ($payload['duration_ms'] ?? 0)),
            'folder' => $folder,
            'read_at' => $folder === 'inbox' ? null : $now,
            'deleted_at' => null,
            'audio_relpath' => $destRel,
            'bytes' => $bytes,
            'email_status' => $emailStatus,
            'email_attempts' => 0,
            'email_last_error' => null,
            'emailed_at' => null,
            'asset_id' => null,
            'transcript_id' => null,
            'transcript_status' => 'none',
            'received_at' => (string) ($payload['received_at'] ?? $now),
            'asterisk_msg' => isset($payload['asterisk_msg']) ? (string) $payload['asterisk_msg'] : null,
        ]);

        $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $mailbox['id'], [
            'bytes_used' => $used + $bytes,
        ]);

        if ($this->transcription->supported()) {
            $this->transcription->enqueue($tenantId, 'voicemail', $id, $this->storage->absolutePath($tenantId, $destRel));
        }

        $this->log->info('Voicemail', 'message.ingest', 'Ingested voicemail ' . $id);
        if ($emailStatus === 'pending') {
            $this->email->sendForMessage($ctx, $id);
        }

        $row = $this->factory->tenant('vm_messages', $ctx)->find($id);
        if ($folder === 'inbox') {
            $this->events->publish(new DomainEvent(
                id: Ulid::generate(),
                type: 'voicemail.deposited',
                tenantId: $tenantId,
                source: 'voicemail',
                celRowId: null,
                ts: (string) ($row['received_at'] ?? $now),
                payload: [
                    'message_id' => $id,
                    'mailbox_id' => (string) $mailbox['id'],
                    'extension_id' => $extensionId,
                    'caller_id' => (string) ($row['caller_id'] ?? ''),
                    'duration_ms' => (int) ($row['duration_ms'] ?? 0),
                    'bytes' => $bytes,
                    'asterisk_msg' => $row['asterisk_msg'] ?? null,
                ],
            ));
            $this->notifyWebphone(
                $ctx,
                $tenantId,
                $extensionId,
                $id,
                (string) ($row['caller_id'] ?? ''),
                (string) ($row['caller_name'] ?? ''),
                (int) ($row['duration_ms'] ?? 0),
            );
        }

        return [
            'id' => $id,
            'mailbox_id' => $mailbox['id'],
            'email_status' => $row['email_status'] ?? $emailStatus,
            'bytes' => $bytes,
            'audio_relpath' => $destRel,
        ];
    }

    /**
     * In-app + portal realtime notice for the extension owner / linked users.
     */
    private function notifyWebphone(
        TenantContext $ctx,
        string $tenantId,
        string $extensionId,
        string $messageId,
        string $callerId,
        string $callerName,
        int $durationMs,
    ): void {
        if ($extensionId === '') {
            return;
        }
        $from = trim($callerName !== '' ? $callerName . ($callerId !== '' ? ' <' . $callerId . '>' : '') : $callerId);
        if ($from === '') {
            $from = 'Unknown';
        }
        $title = 'New voicemail';
        $body = 'From ' . $from;
        $userIds = [];
        $owner = $this->linkedUsers->ownerForExtension($extensionId);
        if ($owner !== null && isset($owner['id']) && (string) $owner['id'] !== '') {
            $userIds[(string) $owner['id']] = true;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $link) {
            $uid = (string) ($link['user_id'] ?? '');
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
        }
        foreach (array_keys($userIds) as $userId) {
            try {
                $this->notifications->publish(
                    title: $title,
                    body: $body,
                    severity: NotificationSeverity::Info,
                    category: 'voicemail',
                    recipientUserId: $userId,
                    subjectTenantId: $tenantId,
                    sourceModule: 'voicemail',
                    dedupeKey: 'voicemail:msg:' . $messageId,
                    meta: [
                        'message_id' => $messageId,
                        'extension_id' => $extensionId,
                        'caller_id' => $callerId,
                        'path' => '/portal/voicemail',
                    ],
                );
            } catch (\Throwable) {
                /* keep deposit even if notification store fails */
            }
        }
        try {
            $this->presence->fanout($tenantId, [
                'topic' => 'voicemail.deposited',
                'tenant_id' => $tenantId,
                'extension_id' => $extensionId,
                'message_id' => $messageId,
                'caller_id' => $callerId,
                'caller_name' => $callerName,
                'duration_ms' => $durationMs,
            ]);
        } catch (\Throwable) {
            /* Redis optional in some test envs */
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEnabledMailboxByNumber(TenantContext $ctx, string $tenantId, string $number): ?array
    {
        foreach ($this->factory->tenant('vm_mailboxes', $ctx)->where(['enabled' => 1]) as $mb) {
            $ext = $this->extensionForMailbox($ctx, $tenantId, $mb);
            if ($ext !== null && (string) $ext['number'] === $number) {
                return $mb;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array<string, mixed>|null
     */
    private function extensionForMailbox(TenantContext $ctx, string $tenantId, array $mailbox): ?array
    {
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === (string) $mailbox['extension_id']
                && (string) $hint['tenant_id'] === $tenantId) {
                return $hint;
            }
        }
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $mailbox['extension_id']);
        if ($ext === null) {
            return null;
        }

        return [
            'id' => (string) $ext['id'],
            'tenant_id' => $tenantId,
            'number' => (string) ($ext['number'] ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function existingByAsteriskMsg(
        TenantContext $ctx,
        string $mailboxId,
        string $msgId,
        string $basename,
        int $durationSec,
        string $callerId,
        string $logical = 'inbox',
        int $origtime = 0,
        string $dir = '',
    ): ?array {
        $logical = MessageService::normalizeFolder($logical);
        $live = [];
        foreach ($this->factory->tenant('vm_messages', $ctx)->where(['mailbox_id' => $mailboxId]) as $row) {
            if (($row['deleted_at'] ?? null) !== null && $row['deleted_at'] !== '') {
                continue;
            }
            $live[] = $row;
        }

        // Stable Asterisk msg_id wins across folders (heard leftovers must not re-enter New).
        if ($msgId !== '') {
            foreach ($live as $row) {
                if ((string) ($row['asterisk_msg'] ?? '') === $msgId) {
                    return $row;
                }
            }
        }

        $sameFolder = [];
        foreach ($live as $row) {
            $folder = MessageService::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
            if ($folder === $logical) {
                $sameFolder[] = $row;
            }
        }
        foreach ($sameFolder as $row) {
            $stored = (string) ($row['asterisk_msg'] ?? '');
            if ($basename !== '' && $stored === $basename) {
                return $row;
            }
        }

        // Fingerprint: same deposit (origtime + duration + caller) in any folder.
        if ($origtime > 0) {
            $hits = [];
            foreach ($live as $row) {
                if ($this->rowMatchesDeposit($row, $durationSec, $callerId, $origtime)) {
                    $hits[] = $row;
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        $orphans = [];
        foreach ($sameFolder as $row) {
            $stored = (string) ($row['asterisk_msg'] ?? '');
            if ($dir !== '' && $stored !== '' && preg_match('/^msg\d+$/', $stored) === 1 && is_file($dir . '/' . $stored . '.txt')) {
                continue;
            }
            if ($this->rowLooksRenamed($row, $basename, $durationSec, $callerId, $origtime)) {
                $orphans[] = $row;
            }
        }
        if (count($orphans) === 1) {
            return $orphans[0];
        }

        return null;
    }

    /**
     * A message that was deleted here while the phone still has its copy. It must not come back as new.
     *
     * @param array<string, mixed> $meta from the Asterisk .txt file
     * @return array<string, mixed>|null
     */
    private function deletedMessage(TenantContext $ctx, string $mailboxId, string $msgId, array $meta): ?array
    {
        foreach ($this->factory->tenant('vm_messages', $ctx)->where(['mailbox_id' => $mailboxId]) as $row) {
            if (($row['deleted_at'] ?? null) === null || $row['deleted_at'] === '') {
                continue;
            }
            $stored = (string) ($row['asterisk_msg'] ?? '');
            $byFile = $stored !== '' && preg_match('/^msg\d+$/', $stored) === 1;
            $sentAt = (int) ($meta['origtime'] ?? 0);
            if (($msgId !== '' && $stored === $msgId) || ($byFile && $sentAt > 0 && strtotime((string) $row['received_at'] . ' UTC') === $sentAt)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowMatchesDeposit(array $row, int $durationSec, string $callerId, int $origtime): bool
    {
        if ($origtime <= 0) {
            return false;
        }
        $received = strtotime((string) ($row['received_at'] ?? '') . ' UTC');
        if ($received === false || abs($received - $origtime) > 120) {
            return false;
        }
        $cid = (string) ($row['caller_id'] ?? '');
        if ($callerId !== '' && $cid !== '' && $cid !== $callerId) {
            return false;
        }
        $dur = (int) round(((int) ($row['duration_ms'] ?? 0)) / 1000);
        if ($durationSec > 0 && $dur > 0 && $dur !== $durationSec) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowLooksRenamed(
        array $row,
        string $basename,
        int $durationSec,
        string $callerId,
        int $origtime,
    ): bool {
        $stored = (string) ($row['asterisk_msg'] ?? '');
        if ($stored !== '' && $stored === $basename) {
            return false;
        }
        if ($this->rowMatchesDeposit($row, $durationSec, $callerId, $origtime)) {
            return true;
        }
        // Same-folder rename without origtime: require both duration and caller.
        $cid = (string) ($row['caller_id'] ?? '');
        if ($callerId === '' || $cid === '' || $cid !== $callerId) {
            return false;
        }
        $dur = (int) round(((int) ($row['duration_ms'] ?? 0)) / 1000);

        return $durationSec > 0 && $dur === $durationSec;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rememberAsteriskMsg(TenantContext $ctx, array $row, string $token): void
    {
        $token = trim($token);
        if ($token === '' || (string) ($row['asterisk_msg'] ?? '') === $token) {
            return;
        }
        $this->factory->tenant('vm_messages', $ctx)->update((string) $row['id'], [
            'asterisk_msg' => $token,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function reconcileFolder(TenantContext $ctx, array $row, string $logical): void
    {
        if (($row['deleted_at'] ?? null) !== null && $row['deleted_at'] !== '') {
            return;
        }
        $next = MessageService::normalizeFolder($logical);
        $prev = MessageService::normalizeFolder((string) ($row['folder'] ?? 'inbox'));
        if ($prev === $next) {
            return;
        }
        // Filename compact after a listen must not pull a heard message back to New.
        if ($next === 'inbox' && $prev !== 'inbox') {
            return;
        }
        $patch = ['folder' => $next];
        if ($next !== 'inbox' && (($row['read_at'] ?? null) === null || $row['read_at'] === '')) {
            $patch['read_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->factory->tenant('vm_messages', $ctx)->update((string) $row['id'], $patch);
    }

    private function findAudio(string $inbox, string $base): ?string
    {
        $wav = $inbox . '/' . $base . '.wav';
        if (is_file($wav)) {
            return $wav;
        }
        foreach (['WAV', 'gsm', 'WAV49'] as $extn) {
            $cand = $inbox . '/' . $base . '.' . $extn;
            if (is_file($cand)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function parseAsteriskTxt(string $path): array
    {
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
            $out[strtolower(trim($k))] = trim($v);
        }
        if (isset($out['callerid']) && preg_match('/"([^"]*)"\s*<([^>]*)>/', $out['callerid'], $m)) {
            $out['callerid_name'] = $m[1];
            $out['callerid'] = $m[2];
        }

        return $out;
    }

    private function tenantStorageCapBytes(string $tenantId): int
    {
        $license = $this->tenants->license($tenantId);
        $mb = max(1, (int) ($license['voicemail_max_mb'] ?? TenantSip::DEFAULT_VOICEMAIL_MAX_MB));

        return $mb * 1024 * 1024;
    }

    private function tenantBytesUsed(TenantContext $ctx): int
    {
        $sum = 0;
        foreach ($this->factory->tenant('vm_mailboxes', $ctx)->all() as $row) {
            $sum += (int) ($row['bytes_used'] ?? 0);
        }

        return $sum;
    }
}
