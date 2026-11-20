<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Http\SessionSurface;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\RequestStack;

/** Who may see which mailbox / messages. */
final class VoicemailAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function isAdmin(): bool
    {
        $identity = $this->session->requireIdentity();
        if ($identity->isPlatformAdmin) {
            return true;
        }

        return $this->authorizer->can($identity, 'voicemail.admin')
            || $this->authorizer->can($identity, 'voicemail.mailboxes.write');
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    public function canAccessMailbox(array $mailbox, bool $ownOnly = false): bool
    {
        if (!$ownOnly && $this->tenantWideAdmin()) {
            return true;
        }
        $identity = $this->session->requireIdentity();
        if (!$this->authorizer->can($identity, 'voicemail.messages.read')
            && !$this->authorizer->can($identity, 'voicemail.mailboxes.read')) {
            return false;
        }

        return $this->ownsExtension((string) $mailbox['extension_id']);
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    public function assertMailboxWrite(array $mailbox): void
    {
        if ($this->tenantWideAdmin()) {
            return;
        }
        throw new AccessDeniedException('voicemail.mailboxes.write');
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    public function assertMessageWrite(array $mailbox): void
    {
        if ($this->tenantWideAdmin()) {
            return;
        }
        $identity = $this->session->requireIdentity();
        if (!$this->authorizer->can($identity, 'voicemail.messages.write')) {
            throw new AccessDeniedException('voicemail.messages.write');
        }
        if (!$this->ownsExtension((string) $mailbox['extension_id'])) {
            throw new AccessDeniedException('voicemail.messages.write');
        }
    }

    /**
     * Portal owners may upload/clear their own greetings. Tenant-wide admin may
     * do the same for any mailbox in the admin SPA.
     *
     * @param array<string, mixed> $mailbox
     */
    public function assertGreetingWrite(array $mailbox): void
    {
        if ($this->tenantWideAdmin()) {
            return;
        }
        $this->assertMessageWrite($mailbox);
    }

    /**
     * Portal is always the signed-in user's own mailbox, regardless of role.
     * Tenant-wide listing is admin SPA only.
     */
    public function ownMailboxOnly(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return false;
        }

        return SessionSurface::fromRequest($request) === SessionSurface::Portal;
    }

    /**
     * Admin SPA may list every mailbox. Portal never does - even for tenant_admin.
     */
    private function tenantWideAdmin(): bool
    {
        return $this->isAdmin() && !$this->ownMailboxOnly();
    }

    private function ownsExtension(string $extensionId): bool
    {
        $identity = $this->session->requireIdentity();
        $owner = $this->linkedUsers->ownerForExtension($extensionId);
        if ($owner !== null && (string) $owner['id'] === $identity->id) {
            return true;
        }
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $identity->id]) as $link) {
            if ((string) $link['extension_id'] === $extensionId) {
                return true;
            }
        }

        return false;
    }
}
