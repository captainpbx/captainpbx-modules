<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Asterisk keeps its own copy of every message. A message deleted here must go there too. */
final class PhoneMailbox
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly VoicemailStorage $storage,
        private readonly AmiClient $ami,
    ) {
    }

    /**
     * Removes the phone's copy. Never throws: a delete here must not fail because the phone system is away.
     *
     * @param array<string, mixed> $row vm_messages row
     * @return bool true when the phone has no copy of it any more
     */
    public function remove(TenantContext $ctx, array $row): bool
    {
        try {
            $token = trim((string) ($row['asterisk_msg'] ?? ''));
            $mailbox = $this->factory->tenant('vm_mailboxes', $ctx)->find((string) $row['mailbox_id']);
            $ext = $mailbox === null ? null : $this->factory->tenant('extensions_extensions', $ctx)->find((string) ($mailbox['extension_id'] ?? ''));
            $number = trim((string) ($ext['number'] ?? ''));
            $slug = (string) $this->tenants->slug((string) $ctx->tenantId());
            if ($token === '' || $number === '' || $slug === '') {
                return true;
            }
            $received = (int) strtotime((string) ($row['received_at'] ?? '') . ' UTC');
            $find = fn (): ?array => $this->storage->findAsteriskMessage($slug, $number, $token, $received);
            $at = $find();
            if ($at === null) {
                return true;
            }
            if ($at['msg_id'] !== '') {
                $this->ami->removeVoicemail($number, $this->storage->asteriskContext($slug), $at['folder'], $at['msg_id']);
                $at = $find();
            }
            if ($at !== null) {
                $this->storage->unlinkAsteriskMessage($slug, $number, $at['folder'], $at['base']);
            }

            return $at === null || $find() === null;
        } catch (\Throwable) {
            return false;
        }
    }
}
