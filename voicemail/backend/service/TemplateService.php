<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class TemplateService
{
    public const BUILTIN_SUBJECT = '[{{system_name}}] New voicemail for {{extension}} from {{caller_id}}';

    public const BUILTIN_BODY = <<<'TXT'
Hello {{user_name}},

You have a new voicemail on {{system_name}}.

Mailbox: {{extension}} ({{extension_name}})
User: {{user_name}}
Caller: {{caller_name}} <{{caller_id}}>
Duration: {{duration}}
Received: {{received_at}}
Organization: {{organization}}

{{transcript}}
— {{system_name}} voicemail
TXT;

    public const BUILTIN_BODY_HTML = <<<'HTML'
<p style="margin:0 0 12px;font-family:system-ui,Segoe UI,sans-serif;font-size:15px;line-height:1.5;color:#1a1a1a">Hello {{user_name}},</p>
<p style="margin:0 0 16px;font-family:system-ui,Segoe UI,sans-serif;font-size:15px;line-height:1.5;color:#1a1a1a">You have a new voicemail on <strong>{{system_name}}</strong>.</p>
<table cellpadding="0" cellspacing="0" role="presentation" style="border-collapse:collapse;font-family:system-ui,Segoe UI,sans-serif;font-size:14px;line-height:1.5;color:#1a1a1a;margin:0 0 16px">
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">Mailbox</td><td style="padding:6px 0"><strong>{{extension}}</strong> ({{extension_name}})</td></tr>
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">User</td><td style="padding:6px 0">{{user_name}}</td></tr>
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">Caller</td><td style="padding:6px 0">{{caller_name}} &lt;{{caller_id}}&gt;</td></tr>
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">Duration</td><td style="padding:6px 0">{{duration}}</td></tr>
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">Received</td><td style="padding:6px 0">{{received_at}}</td></tr>
  <tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap">Organization</td><td style="padding:6px 0">{{organization}}</td></tr>
</table>
<div style="margin:0 0 16px;font-family:system-ui,Segoe UI,sans-serif;font-size:14px;line-height:1.5;color:#1a1a1a;white-space:pre-wrap">{{transcript}}</div>
<p style="margin:20px 0 0;font-family:system-ui,Segoe UI,sans-serif;font-size:12px;color:#94a3b8">— {{system_name}} voicemail</p>
HTML;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TemplateRenderer $renderer,
    ) {
    }

    /**
     * One voicemail-to-email per organization. Built-in copy until the first save.
     *
     * @return array{saved: bool, subject: string, body_text: string, body_html: ?string}
     */
    public function current(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.templates.read');

        return $this->storedOrBuiltin($this->current->requireTenant());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{saved: bool, subject: string, body_text: string, body_html: ?string}
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.templates.write');
        $ctx = $this->current->requireTenant();
        $subject = trim((string) ($payload['subject'] ?? ''));
        if ($subject === '') {
            throw new ValidationException(['subject' => ['required']]);
        }
        $bodyHtml = array_key_exists('body_html', $payload) && $payload['body_html'] !== null
            ? trim((string) $payload['body_html'])
            : '';
        $bodyText = array_key_exists('body_text', $payload)
            ? (string) $payload['body_text']
            : '';
        if (trim($bodyText) === '' && $bodyHtml === '') {
            throw new ValidationException(['body_text' => ['required']]);
        }
        if ($bodyText !== '') {
            $bodyText = TemplateRenderer::sanitizeTemplateBody($bodyText);
        }
        if ($bodyHtml !== '') {
            $bodyHtml = TemplateRenderer::sanitizeTemplateBody($bodyHtml);
        }
        $fields = [
            'name' => 'Voicemail to email',
            'locale' => 'en',
            'subject' => $subject,
            'body_text' => $bodyText !== '' ? $bodyText : $bodyHtml,
            'body_html' => $bodyHtml !== '' ? $bodyHtml : null,
            'include_transcript' => 'if_ready',
            'is_default' => 1,
        ];
        $keepId = $this->storedId($ctx);
        if ($keepId !== null) {
            $this->factory->tenant('vm_email_templates', $ctx)->update($keepId, $fields);
        } else {
            $keepId = $this->factory->tenant('vm_email_templates', $ctx)->insert($fields);
        }
        foreach ($this->factory->tenant('vm_email_templates', $ctx)->all() as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '' && $id !== $keepId) {
                $this->factory->tenant('vm_email_templates', $ctx)->delete($id);
            }
        }

        return $this->storedOrBuiltin($ctx);
    }

    /**
     * Settings → product name (branding). Falls back to CaptainPBX.
     */
    public function productName(): string
    {
        try {
            $row = $this->factory->system('settings_platform')->all()[0] ?? null;
            $name = trim((string) ($row['product_name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable) {
            // keep default
        }

        return 'CaptainPBX';
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{subject: string, body_text: string, body_html: ?string, variables: list<array{key: string, label: string, example: string}>}
     */
    public function preview(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.templates.read');
        $subject = (string) ($payload['subject'] ?? self::BUILTIN_SUBJECT);
        $body = (string) ($payload['body_text'] ?? self::BUILTIN_BODY);
        $html = isset($payload['body_html']) ? (string) $payload['body_html'] : null;
        $sample = [
            'organization' => 'Acme',
            'tenant_name' => 'Acme',
            'tenant_slug' => 'acme',
            'user_name' => 'Pat Lee',
            'extension' => '100',
            'extension_name' => 'Front desk',
            'mailbox' => '100@vm-acme',
            'caller_id' => '+15551212',
            'caller_name' => 'Alice',
            'cid_num' => '+15551212',
            'cid_name' => 'Alice',
            'duration' => '0:42',
            'duration_seconds' => '42',
            'received_at' => '2026-09-04 12:01',
            'received_at_iso' => '2026-09-04T06:31:00Z',
            'message_id' => '01EXAMPLEMESSAGEID000000',
            'folder' => 'inbox',
            'transcript' => TemplateRenderer::formatTranscriptBlock([
                'status' => 'completed',
                'text' => 'Hi, calling about office hours for Monday.',
                'sentiment_overall' => 'neutral',
                'summary' => 'Caller asked about office hours.',
            ]),
            'system_name' => $this->productName(),
        ];
        if (isset($payload['vars']) && is_array($payload['vars'])) {
            foreach ($payload['vars'] as $k => $v) {
                $sample[strtolower((string) $k)] = is_scalar($v) || $v === null ? $v : null;
            }
        }
        $body = TemplateRenderer::sanitizeTemplateBody($body);
        if ($html !== null && $html !== '') {
            $html = TemplateRenderer::sanitizeTemplateBody($html);
        }
        $htmlVars = $sample;
        $htmlVars['transcript'] = htmlspecialchars((string) $sample['transcript'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return [
            'subject' => $this->renderer->render($subject, $sample),
            'body_text' => $this->renderer->render($body, $sample),
            'body_html' => $html !== null && $html !== '' ? $this->renderer->render($html, $htmlVars) : null,
            'variables' => TemplateRenderer::catalog(),
        ];
    }

    /**
     * Stored row for send, or built-in copy. Never inserts.
     *
     * @return array{saved: bool, subject: string, body_text: string, body_html: ?string}
     */
    public function storedOrBuiltin(TenantContext $ctx): array
    {
        $row = $this->storedRow($ctx);
        if ($row === null) {
            return $this->builtinPublic();
        }

        return $this->publicEmail($row);
    }

    /**
     * @return array{saved: bool, subject: string, body_text: string, body_html: ?string}
     */
    private function builtinPublic(): array
    {
        return [
            'saved' => false,
            'subject' => self::BUILTIN_SUBJECT,
            'body_text' => self::BUILTIN_BODY,
            'body_html' => self::BUILTIN_BODY_HTML,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{saved: bool, subject: string, body_text: string, body_html: ?string}
     */
    private function publicEmail(array $row): array
    {
        $html = $row['body_html'] ?? null;
        $text = TemplateRenderer::sanitizeTemplateBody((string) ($row['body_text'] ?? self::BUILTIN_BODY));
        $htmlOut = $html !== null && $html !== ''
            ? TemplateRenderer::sanitizeTemplateBody((string) $html)
            : null;

        return [
            'saved' => true,
            'subject' => (string) ($row['subject'] ?? self::BUILTIN_SUBJECT),
            'body_text' => $text,
            'body_html' => $htmlOut,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function storedRow(TenantContext $ctx): ?array
    {
        foreach ($this->factory->tenant('vm_email_templates', $ctx)->where(['is_default' => 1]) as $row) {
            return $row;
        }
        foreach ($this->factory->tenant('vm_email_templates', $ctx)->all() as $row) {
            return $row;
        }

        return null;
    }

    private function storedId(TenantContext $ctx): ?string
    {
        $row = $this->storedRow($ctx);
        if ($row === null) {
            return null;
        }
        $id = trim((string) ($row['id'] ?? ''));

        return $id !== '' ? $id : null;
    }
}
