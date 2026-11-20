<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/** Resolve owning user for a call recording or voicemail message. */
final class CaptainAiOwnerResolver
{
    public function __construct(
        private readonly RecordsFactory $factory,
    ) {
    }

    public function resolve(string $tenantId, string $sourceType, string $sourceId): ?string
    {
        $ctx = TenantContext::forTenant($tenantId);
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            return $this->ownerForLinkedid($ctx, $sourceId);
        }
        if ($sourceType === 'voicemail') {
            return $this->ownerForVoicemail($ctx, $sourceId);
        }

        return null;
    }

    /**
     * Both sides of a call recording or voicemail.
     * A is the caller. B is the other party (extension, outside number, or mailbox).
     *
     * @return array{a: array{number: string, name: string}, b: array{number: string, name: string}}
     */
    public function parties(string $tenantId, string $sourceType, string $sourceId): array
    {
        $blank = ['number' => '', 'name' => ''];
        $a = $blank;
        $b = $blank;
        if ($tenantId === '' || $sourceId === '') {
            return ['a' => $a, 'b' => $b];
        }
        $ctx = TenantContext::forTenant($tenantId);
        if (in_array($sourceType, ['call_recording', 'recording', 'call'], true)) {
            foreach ($this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $sourceId]) as $cdr) {
                $a['number'] = $this->partyNumber($cdr, 'source', 'src');
                $b['number'] = $this->partyNumber($cdr, 'destination', 'dst');
                break;
            }
        } elseif ($sourceType === 'voicemail') {
            try {
                $msg = $this->factory->tenant('vm_messages', $ctx)->find($sourceId);
            } catch (\Throwable) {
                $msg = null;
            }
            if ($msg !== null) {
                $a['number'] = trim((string) ($msg['caller_id'] ?? ''));
                $a['name'] = trim((string) ($msg['caller_name'] ?? ''));
                $mailboxId = (string) ($msg['mailbox_id'] ?? '');
                if ($mailboxId !== '') {
                    try {
                        $box = $this->factory->tenant('vm_mailboxes', $ctx)->find($mailboxId);
                    } catch (\Throwable) {
                        $box = null;
                    }
                    if ($box !== null) {
                        $extId = (string) ($box['extension_id'] ?? '');
                        if ($extId !== '') {
                            try {
                                $ext = $this->factory->tenant('extensions_extensions', $ctx)->find($extId);
                            } catch (\Throwable) {
                                $ext = null;
                            }
                            if ($ext !== null) {
                                $b['number'] = trim((string) ($ext['number'] ?? ''));
                                $b['name'] = trim((string) ($ext['display_name'] ?? ''));
                            }
                        }
                    }
                }
            }
        }
        $a = $this->withExtensionName($ctx, $a);
        $b = $this->withExtensionName($ctx, $b);

        return ['a' => $a, 'b' => $b];
    }

    /**
     * @param array{number: string, name: string} $party
     * @return array{number: string, name: string}
     */
    private function withExtensionName(TenantContext $ctx, array $party): array
    {
        if ($party['name'] !== '' || $party['number'] === '') {
            return $party;
        }
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
            if ((string) ($ext['number'] ?? '') === $party['number']) {
                $party['name'] = trim((string) ($ext['display_name'] ?? ''));
                break;
            }
        }

        return $party;
    }

    /** CDR direction for a recording linkedid (inbound|outbound|internal|unknown). */
    public function directionForLinkedid(string $tenantId, string $linkedid): string
    {
        if ($linkedid === '') {
            return 'unknown';
        }
        $ctx = TenantContext::forTenant($tenantId);
        foreach ($this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $linkedid]) as $cdr) {
            $dir = strtolower(trim((string) ($cdr['direction'] ?? '')));
            if ($dir !== '') {
                return $dir;
            }
        }

        return 'unknown';
    }

    private function ownerForLinkedid(TenantContext $ctx, string $linkedid): ?string
    {
        $extId = null;
        foreach ($this->factory->tenant('cdr_records', $ctx)->where(['linkedid' => $linkedid]) as $cdr) {
            $dst = $this->partyNumber($cdr, 'destination', 'dst');
            $src = $this->partyNumber($cdr, 'source', 'src');
            foreach ([$dst, $src] as $num) {
                if ($num === '') {
                    continue;
                }
                foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                    if ((string) ($ext['number'] ?? '') === $num) {
                        $extId = (string) $ext['id'];
                        break 2;
                    }
                }
            }
        }
        if ($extId === null) {
            return null;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->all() as $link) {
            if ((string) ($link['extension_id'] ?? '') === $extId) {
                return (string) ($link['user_id'] ?? '') ?: null;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $cdr */
    private function partyNumber(array $cdr, string $primary, string $legacy): string
    {
        $value = trim((string) ($cdr[$primary] ?? ''));
        if ($value !== '') {
            return $value;
        }

        return trim((string) ($cdr[$legacy] ?? ''));
    }

    private function ownerForVoicemail(TenantContext $ctx, string $messageId): ?string
    {
        try {
            $msg = $this->factory->tenant('vm_messages', $ctx)->find($messageId);
        } catch (\Throwable) {
            return null;
        }
        if ($msg === null) {
            return null;
        }
        $mailboxId = (string) ($msg['mailbox_id'] ?? '');
        if ($mailboxId === '') {
            return null;
        }
        try {
            $box = $this->factory->tenant('vm_mailboxes', $ctx)->find($mailboxId);
        } catch (\Throwable) {
            return null;
        }
        if ($box === null) {
            return null;
        }
        $userId = (string) ($box['user_id'] ?? $box['owner_user_id'] ?? '');
        if ($userId !== '') {
            return $userId;
        }
        $extId = (string) ($box['extension_id'] ?? '');
        if ($extId === '') {
            return null;
        }
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->all() as $link) {
            if ((string) ($link['extension_id'] ?? '') === $extId) {
                return (string) ($link['user_id'] ?? '') ?: null;
            }
        }

        return null;
    }
}
