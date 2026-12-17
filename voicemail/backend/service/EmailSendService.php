<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Mail\Mailer;
use CaptainPbx\CaptainCore\Media\TranscriptLookup;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class EmailSendService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TemplateService $templates,
        private readonly TemplateRenderer $renderer,
        private readonly VoicemailStorage $storage,
        private readonly Mailer $mailer,
        private readonly ExtensionLookup $extensions,
        private readonly TenantLookup $tenants,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly AppLogger $log,
        private readonly TranscriptLookup $transcripts,
        private readonly PhoneMailbox $phone,
    ) {
    }

    public function retryForCurrentTenant(string $messageId): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.admin');
        $this->sendForMessage($this->current->requireTenant(), $messageId);
    }

    public function sendForMessage(TenantContext $ctx, string $messageId): void
    {
        $row = $this->factory->tenant('vm_messages', $ctx)->find($messageId);
        if ($row === null) {
            return;
        }
        $mb = $this->factory->tenant('vm_mailboxes', $ctx)->find((string) $row['mailbox_id']);
        if ($mb === null) {
            return;
        }
        $mode = (string) ($mb['email_mode'] ?? 'off');
        if ($mode === 'off') {
            $this->factory->tenant('vm_messages', $ctx)->update($messageId, [
                'email_status' => 'skipped',
            ]);

            return;
        }
        $emails = $this->decodeEmails($mb);
        if ($emails === []) {
            $this->factory->tenant('vm_messages', $ctx)->update($messageId, [
                'email_status' => 'failed',
                'email_last_error' => 'No recipients',
                'email_attempts' => (int) ($row['email_attempts'] ?? 0) + 1,
            ]);

            return;
        }

        $tenantId = $ctx->tenantId();
        $slug = $this->tenants->slug($tenantId) ?? '';
        $orgName = trim((string) ($this->tenants->name($tenantId) ?? ''));
        if ($orgName === '') {
            $orgName = $slug;
        }
        $ext = null;
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['id'] === (string) $mb['extension_id'] && (string) $hint['tenant_id'] === $tenantId) {
                $ext = $hint;
                break;
            }
        }
        $userName = $this->ownerDisplayName($ctx, (string) ($mb['extension_id'] ?? ''));
        if ($userName === '') {
            $userName = trim((string) ($ext['display_name'] ?? ''));
        }
        $tpl = $this->templates->storedOrBuiltin($ctx);

        $durationSec = (int) floor(((int) ($row['duration_ms'] ?? 0)) / 1000);
        $lookup = null;
        try {
            $lookup = $this->transcripts->get((string) $ctx->tenantId(), 'voicemail', $messageId);
        } catch (\Throwable) {
            $lookup = null;
        }
        $transcript = TemplateRenderer::formatTranscriptBlock($lookup);
        $vars = [
            'organization' => $orgName,
            'tenant_name' => $orgName,
            'tenant_slug' => $slug,
            'user_name' => $userName,
            'extension' => $ext['number'] ?? '',
            'extension_name' => $ext['display_name'] ?? '',
            'mailbox' => ($ext['number'] ?? '') . '@' . $this->storage->asteriskContext($slug),
            'caller_id' => (string) ($row['caller_id'] ?? ''),
            'caller_name' => (string) ($row['caller_name'] ?? ''),
            'cid_num' => (string) ($row['caller_id'] ?? ''),
            'cid_name' => (string) ($row['caller_name'] ?? ''),
            'duration' => sprintf('%d:%02d', intdiv($durationSec, 60), $durationSec % 60),
            'duration_seconds' => (string) $durationSec,
            'received_at' => (string) ($row['received_at'] ?? ''),
            'received_at_iso' => (string) ($row['received_at'] ?? ''),
            'message_id' => $messageId,
            'folder' => (string) ($row['folder'] ?? 'inbox'),
            'transcript' => $transcript,
            'system_name' => $this->templates->productName(),
        ];
        $htmlVars = $vars;
        $htmlVars['transcript'] = htmlspecialchars($transcript, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $subjectTpl = (string) ($tpl['subject'] ?? TemplateService::BUILTIN_SUBJECT);
        $textTpl = TemplateRenderer::sanitizeTemplateBody((string) ($tpl['body_text'] ?? TemplateService::BUILTIN_BODY));
        $htmlTpl = isset($tpl['body_html']) && $tpl['body_html'] !== null && $tpl['body_html'] !== ''
            ? TemplateRenderer::sanitizeTemplateBody((string) $tpl['body_html'])
            : null;

        $subject = $this->renderer->render($subjectTpl, $vars);
        $bodyText = $this->renderer->render($textTpl, $vars);
        $bodyHtml = $htmlTpl !== null ? $this->renderer->render($htmlTpl, $htmlVars) : null;

        $attachments = [];
        if ($mode === 'attach') {
            try {
                $path = $this->storage->absolutePath($tenantId, (string) $row['audio_relpath']);
                if (is_file($path)) {
                    $attachments[] = [
                        'path' => $path,
                        'filename' => 'voicemail-' . ($ext['number'] ?? 'msg') . '.wav',
                        'content_type' => 'audio/wav',
                    ];
                }
            } catch (\Throwable) {
                // send without attachment
            }
        }

        $attempts = (int) ($row['email_attempts'] ?? 0) + 1;
        try {
            foreach ($emails as $to) {
                $this->mailer->send($to, $subject, $bodyText, $bodyHtml, $attachments);
            }
            $this->factory->tenant('vm_messages', $ctx)->update($messageId, [
                'email_status' => 'sent',
                'email_attempts' => $attempts,
                'email_last_error' => null,
                'emailed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if ((string) ($mb['retain_policy'] ?? 'keep') === 'delete_after_success') {
                $this->factory->tenant('vm_messages', $ctx)->update($messageId, [
                    'deleted_at' => gmdate('Y-m-d H:i:s'),
                ]);
                $bytes = (int) ($row['bytes'] ?? 0);
                $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $mb['id'], [
                    'bytes_used' => max(0, (int) ($mb['bytes_used'] ?? 0) - $bytes),
                ]);
                $this->phone->remove($ctx, $row);
            }
            $this->log->info('Voicemail', 'email.sent', 'Voicemail email sent for ' . $messageId);
        } catch (\Throwable $e) {
            $this->factory->tenant('vm_messages', $ctx)->update($messageId, [
                'email_status' => 'failed',
                'email_attempts' => $attempts,
                'email_last_error' => substr($e->getMessage(), 0, 500),
            ]);
            $this->log->warning('Voicemail', 'email.failed', $e->getMessage());
        }
    }

    /**
     * Retry pending/failed emails (platform job).
     *
     * @return array{sent: int, failed: int}
     */
    public function retryPending(): array
    {
        $sent = 0;
        $failed = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('vm_messages', $ctx)->all() as $row) {
                $status = (string) ($row['email_status'] ?? '');
                if (!in_array($status, ['pending', 'failed'], true)) {
                    continue;
                }
                if ((int) ($row['email_attempts'] ?? 0) >= 5) {
                    continue;
                }
                if ($row['deleted_at'] !== null && $row['deleted_at'] !== '') {
                    continue;
                }
                $before = (string) ($row['email_status'] ?? '');
                $this->sendForMessage($ctx, (string) $row['id']);
                $after = $this->factory->tenant('vm_messages', $ctx)->find((string) $row['id']);
                if (($after['email_status'] ?? '') === 'sent') {
                    ++$sent;
                } elseif ($before !== 'sent') {
                    ++$failed;
                }
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return list<string>
     */
    private function decodeEmails(array $mailbox): array
    {
        try {
            $decoded = json_decode((string) ($mailbox['email_to'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $email) {
            $email = trim((string) $email);
            if ($email !== '') {
                $out[] = $email;
            }
        }

        return $out;
    }

    private function ownerDisplayName(TenantContext $ctx, string $extensionId): string
    {
        if ($extensionId === '') {
            return '';
        }
        $ownerId = '';
        foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['extension_id' => $extensionId]) as $link) {
            if ((string) ($link['relation'] ?? '') === 'owner') {
                $ownerId = trim((string) ($link['user_id'] ?? ''));
                break;
            }
        }
        if ($ownerId === '') {
            return '';
        }
        $profile = $this->factory->global('users_profiles')->find($ownerId);
        if ($profile === null) {
            return '';
        }

        return trim((string) ($profile['display_name'] ?? ''));
    }
}
