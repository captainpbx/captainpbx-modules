<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Portal\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Security\PortalHandoff;
use CaptainPbx\CaptainCore\Security\UserSessionGate;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

/**
 * One-time admin→portal open. Ticket is random; only SHA-256 is stored in MariaDB.
 * TTL 60s, single use. Issue uses the admin session cookie; consume uses the portal cookie.
 */
final class PortalHandoffService implements PortalHandoff
{
    private const TTL_SECONDS = 60;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
        private readonly RecordsFactory $factory,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly UserSessionGate $auth,
        private readonly AuditHook $audit,
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function issueForExtension(string $extensionId): array
    {
        $actor = $this->session->requireIdentity();
        $this->authorizer->authorize($actor, 'extensions.portal_open');
        if ($this->session->mfaState() !== AuthSession::MFA_OK) {
            throw new ConflictException('Complete multi-factor authentication before opening a portal');
        }
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        if ($this->factory->tenant('extensions_extensions', $ctx)->find($extensionId) === null) {
            throw new NotFoundException('Extension not found');
        }
        $owner = $this->linkedUsers->ownerForExtension($extensionId);
        if ($owner === null || ($owner['id'] ?? '') === '') {
            throw new ConflictException('This extension has no linked portal user');
        }
        $targetUserId = (string) $owner['id'];
        $ticket = bin2hex(random_bytes(32));
        $expires = $this->clock->now()->modify('+' . self::TTL_SECONDS . ' seconds');
        $this->purgeExpired();
        $this->factory->system('portal_handoff_tickets')->insert([
            'token_hash' => hash('sha256', $ticket),
            'target_user_id' => $targetUserId,
            'subject_tenant_id' => $tenantId,
            'extension_id' => $extensionId,
            'actor_user_id' => $actor->id,
            'expires_at' => $expires->format('Y-m-d H:i:s.u'),
            'used_at' => null,
        ]);
        $this->audit->record(new AuditEvent(
            'portal.handoff.issue',
            'extensions_extensions',
            TableKind::TENANT,
            $extensionId,
            $tenantId,
            null,
            [
                'target_user_id' => $targetUserId,
                'actor_user_id' => $actor->id,
                'expires_in' => self::TTL_SECONDS,
            ],
        ));

        return [
            'ticket' => $ticket,
            'expires_in' => self::TTL_SECONDS,
            'open_path' => '/portal/handoff?ticket=' . rawurlencode($ticket),
        ];
    }

    public function consume(string $ticket): array
    {
        $ticket = trim($ticket);
        if ($ticket === '' || !preg_match('/^[a-f0-9]{64}$/', $ticket)) {
            throw new ConflictException('Invalid or expired portal open link');
        }
        $payload = $this->takeTicket($ticket);
        if ($payload === null) {
            throw new ConflictException('Invalid or expired portal open link');
        }
        $targetUserId = (string) ($payload['target_user_id'] ?? '');
        $tenantId = (string) ($payload['subject_tenant_id'] ?? '');
        $actorUserId = (string) ($payload['actor_user_id'] ?? '');
        $extensionId = (string) ($payload['extension_id'] ?? '');
        if ($targetUserId === '' || $tenantId === '') {
            throw new ConflictException('Invalid or expired portal open link');
        }
        $user = $this->auth->establishAsUser($targetUserId, $tenantId, $actorUserId !== '' ? $actorUserId : null);
        $this->audit->record(new AuditEvent(
            'portal.handoff.consume',
            'extensions_extensions',
            TableKind::TENANT,
            $extensionId !== '' ? $extensionId : $targetUserId,
            $tenantId,
            null,
            [
                'target_user_id' => $targetUserId,
                'actor_user_id' => $actorUserId,
            ],
        ));

        return $user;
    }

    /** @return array<string, mixed>|null */
    private function takeTicket(string $ticket): ?array
    {
        $hash = hash('sha256', $ticket);
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');

        return $this->db->transactional(function () use ($hash, $now): ?array {
            $rows = $this->db->execute(
                'SELECT id, target_user_id, subject_tenant_id, extension_id, actor_user_id, expires_at, used_at
                 FROM portal_handoff_tickets
                 WHERE token_hash = ?
                 LIMIT 1
                 FOR UPDATE',
                [$hash],
            )->fetchAll();
            if ($rows === []) {
                return null;
            }
            $row = $rows[0];
            if (($row['used_at'] ?? null) !== null && (string) $row['used_at'] !== '') {
                return null;
            }
            if ((string) ($row['expires_at'] ?? '') < $now) {
                $this->db->execute('DELETE FROM portal_handoff_tickets WHERE id = ?', [(string) $row['id']]);

                return null;
            }
            $this->db->execute(
                'UPDATE portal_handoff_tickets SET used_at = ? WHERE id = ? AND used_at IS NULL',
                [$now, (string) $row['id']],
            );
            // Best-effort cleanup of this row after consume (already marked used).
            $this->db->execute('DELETE FROM portal_handoff_tickets WHERE id = ?', [(string) $row['id']]);

            return [
                'target_user_id' => (string) $row['target_user_id'],
                'subject_tenant_id' => (string) $row['subject_tenant_id'],
                'extension_id' => (string) $row['extension_id'],
                'actor_user_id' => (string) $row['actor_user_id'],
            ];
        });
    }

    private function purgeExpired(): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $this->db->execute(
            'DELETE FROM portal_handoff_tickets WHERE expires_at < ? OR used_at IS NOT NULL',
            [$now],
        );
    }
}
