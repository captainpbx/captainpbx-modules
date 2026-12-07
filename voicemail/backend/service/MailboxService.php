<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\VoicemailDialHints;
use CaptainPbx\CaptainCore\Telephony\VoicemailMailboxPort;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;

final class MailboxService implements VoicemailMailboxPort, VoicemailDialHints
{
    private const DEFAULT_OPTIONS = [
        'say_caller_id' => false,
        'play_envelope' => true,
        'say_duration' => true,
        'say_duration_min_minutes' => 2,
        'review_before_save' => false,
        'operator_escape' => false,
        'move_heard' => true,
        'temp_greeting_warn' => true,
        'volgain' => 0,
        'force_greeting' => false,
        'next_after_cmd' => false,
        'min_secs' => 0,
        'max_silence' => 10,
        'skip_ms' => 3000,
        'max_greet' => 60,
    ];

    private const DEFAULT_MAX_MESSAGES = 100;

    private const DEFAULT_MAX_MESSAGE_SECS = 180;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $applyState,
        private readonly AppLogger $log,
        private readonly VoicemailAccess $access,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('vm_mailboxes', $ctx)->all() as $row) {
            if (!$this->access->canAccessMailbox($row)) {
                continue;
            }
            $out[] = $this->publicRow($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');

        return $this->publicRow($this->requireMailbox($id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function enable(array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.write');
        $ctx = $this->current->requireTenant();
        $extensionId = trim((string) ($payload['extension_id'] ?? ''));
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->find($extensionId);
        if ($ext === null) {
            throw new ValidationException(['extension_id' => ['unknown']]);
        }
        $existing = $this->factory->tenant('vm_mailboxes', $ctx)->where(['extension_id' => $extensionId]);
        if ($existing !== []) {
            $id = (string) $existing[0]['id'];
            $this->factory->tenant('vm_mailboxes', $ctx)->update($id, [
                'enabled' => 1,
                'pin' => $this->normalizePin($payload['pin'] ?? $existing[0]['pin'] ?? $ext['number']),
            ]);
            if ($touchApply) {
                $this->applyState->markPending();
            }

            return $this->get($id);
        }
        $emailTo = $this->normalizeEmailList($payload['email_to'] ?? []);
        $tenantCapBytes = $this->tenantStorageCapBytes($ctx);
        $id = $this->factory->tenant('vm_mailboxes', $ctx)->insert([
            'extension_id' => $extensionId,
            'enabled' => 1,
            'pin' => $this->normalizePin($payload['pin'] ?? $ext['number']),
            'email_mode' => 'off',
            'attach_format' => 'wav',
            'retain_policy' => 'keep',
            'email_to' => json_encode($emailTo, JSON_THROW_ON_ERROR),
            'template_id' => null,
            'max_messages' => (int) ($payload['max_messages'] ?? self::DEFAULT_MAX_MESSAGES),
            'max_message_secs' => (int) ($payload['max_message_secs'] ?? self::DEFAULT_MAX_MESSAGE_SECS),
            'max_storage_bytes' => (int) ($payload['max_storage_bytes'] ?? $tenantCapBytes),
            'bytes_used' => 0,
            'transcribe' => 0,
            'options_json' => json_encode(self::DEFAULT_OPTIONS, JSON_THROW_ON_ERROR),
            'timezone' => null,
        ]);
        $this->log->info('Voicemail', 'mailbox.enable', 'Enabled mailbox for ' . $ext['number']);
        if ($touchApply) {
            $this->applyState->markPending();
        }

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, bool $touchApply = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.write');
        $row = $this->requireMailbox($id, true);
        $ctx = $this->current->requireTenant();
        $patch = [];
        if (array_key_exists('enabled', $payload)) {
            $patch['enabled'] = !empty($payload['enabled']) ? 1 : 0;
        }
        if (array_key_exists('pin', $payload)) {
            $patch['pin'] = $this->normalizePin($payload['pin']);
        }
        if (array_key_exists('email_mode', $payload)) {
            $mode = strtolower(trim((string) $payload['email_mode']));
            if (!in_array($mode, ['off', 'notify', 'attach'], true)) {
                throw new ValidationException(['email_mode' => ['invalid']]);
            }
            $patch['email_mode'] = $mode;
        }
        if (array_key_exists('attach_format', $payload)) {
            $fmt = strtolower(trim((string) $payload['attach_format']));
            $patch['attach_format'] = $fmt === 'mp3' ? 'mp3' : 'wav';
        }
        if (array_key_exists('retain_policy', $payload)) {
            $ret = strtolower(trim((string) $payload['retain_policy']));
            $patch['retain_policy'] = $ret === 'delete_after_success' ? 'delete_after_success' : 'keep';
        }
        if (array_key_exists('email_to', $payload)) {
            $patch['email_to'] = json_encode($this->normalizeEmailList($payload['email_to']), JSON_THROW_ON_ERROR);
        }
        foreach (['max_messages', 'max_message_secs', 'max_storage_bytes'] as $k) {
            if (array_key_exists($k, $payload)) {
                $patch[$k] = max(0, (int) $payload[$k]);
            }
        }
        if (array_key_exists('transcribe', $payload)) {
            $patch['transcribe'] = !empty($payload['transcribe']) ? 1 : 0;
        }
        if (array_key_exists('timezone', $payload)) {
            $patch['timezone'] = trim((string) $payload['timezone']) ?: null;
        }
        if (array_key_exists('options', $payload) && is_array($payload['options'])) {
            $opts = array_merge($this->decodeOptions($row), $payload['options']);
            $patch['options_json'] = json_encode($opts, JSON_THROW_ON_ERROR);
        }
        if ($patch !== []) {
            $this->factory->tenant('vm_mailboxes', $ctx)->update($id, $patch);
            if ($touchApply) {
                $this->applyState->markPending();
            }
        }

        return $this->get($id);
    }

    public function disable(string $id): array
    {
        return $this->update($id, ['enabled' => false]);
    }

    /**
     * Tenant-wide voicemail policy (applied to every mailbox in the tenant).
     *
     * @return array<string, mixed>
     */
    public function tenantSettings(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');
        $boxes = $this->list();
        $defaults = $this->tenantDefaultsShape();
        if ($boxes === []) {
            return [
                ...$defaults,
                'mailbox_count' => 0,
            ];
        }
        $first = $boxes[0];

        return [
            'retain_policy' => (string) ($first['retain_policy'] ?? 'keep'),
            'max_messages' => (int) ($first['max_messages'] ?? self::DEFAULT_MAX_MESSAGES),
            'max_message_secs' => (int) ($first['max_message_secs'] ?? self::DEFAULT_MAX_MESSAGE_SECS),
            'options' => is_array($first['options'] ?? null) ? $first['options'] : self::DEFAULT_OPTIONS,
            'mailbox_count' => count($boxes),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateTenantSettings(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.write');
        $boxes = $this->list();
        if ($boxes === []) {
            throw new ValidationException(['mailboxes' => ['none']]);
        }
        $patch = $this->normalizeTenantPatch($payload);
        foreach ($boxes as $box) {
            $this->update((string) $box['id'], $patch);
        }

        return $this->tenantSettings();
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantDefaultsShape(): array
    {
        return [
            'retain_policy' => 'keep',
            'max_messages' => self::DEFAULT_MAX_MESSAGES,
            'max_message_secs' => self::DEFAULT_MAX_MESSAGE_SECS,
            'options' => self::DEFAULT_OPTIONS,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizeTenantPatch(array $payload): array
    {
        $patch = [];
        foreach (['retain_policy', 'max_messages', 'max_message_secs', 'options'] as $key) {
            if (array_key_exists($key, $payload)) {
                $patch[$key] = $payload[$key];
            }
        }

        return $patch;
    }

    public function syncFromExtension(string $extensionId, array $opts): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        $enabled = !empty($opts['enabled']);
        $rows = $this->factory->tenant('vm_mailboxes', $ctx)->where(['extension_id' => $extensionId]);
        if (!$enabled) {
            if ($rows !== []) {
                $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $rows[0]['id'], ['enabled' => 0]);
                if (($opts['touch_apply'] ?? true) !== false) {
                    $this->applyState->markPending();
                }
            }

            return;
        }
        $pin = $this->normalizePin($opts['pin'] ?? '');
        $email = trim((string) ($opts['email'] ?? ''));
        $emails = $email !== '' ? [$email] : [];
        $mode = strtolower(trim((string) ($opts['email_mode'] ?? '')));
        if (!in_array($mode, ['off', 'notify', 'attach'], true)) {
            // Legacy: attach flag + email address.
            if ($emails !== [] && !empty($opts['attach'])) {
                $mode = 'attach';
            } elseif ($emails !== []) {
                $mode = 'notify';
            } else {
                $mode = 'off';
            }
        }
        if ($mode !== 'off' && $emails === []) {
            $mode = 'off';
        }
        $attachFormat = strtolower(trim((string) ($opts['attach_format'] ?? 'wav'))) === 'mp3' ? 'mp3' : 'wav';
        if ($rows === []) {
            $this->factory->tenant('vm_mailboxes', $ctx)->insert([
                'extension_id' => $extensionId,
                'enabled' => 1,
                'pin' => $pin !== '' ? $pin : '0000',
                'email_mode' => $mode,
                'attach_format' => $attachFormat,
                'retain_policy' => 'keep',
                'email_to' => json_encode($emails, JSON_THROW_ON_ERROR),
                'template_id' => null,
                'max_messages' => self::DEFAULT_MAX_MESSAGES,
                'max_message_secs' => self::DEFAULT_MAX_MESSAGE_SECS,
                'max_storage_bytes' => $this->tenantStorageCapBytes($ctx),
                'bytes_used' => 0,
                'transcribe' => 0,
                'options_json' => json_encode(self::DEFAULT_OPTIONS, JSON_THROW_ON_ERROR),
                'timezone' => null,
            ]);
        } else {
            $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $rows[0]['id'], [
                'enabled' => 1,
                'pin' => $pin !== '' ? $pin : (string) ($rows[0]['pin'] ?? '0000'),
                'email_to' => json_encode($emails, JSON_THROW_ON_ERROR),
                'email_mode' => $mode,
                'attach_format' => $attachFormat,
            ]);
        }
        if (($opts['touch_apply'] ?? true) !== false) {
            $this->applyState->markPending();
        }
    }

    public function removeForExtension(string $extensionId): void
    {
        $ctx = $this->current->context();
        if (!$ctx->isTenant()) {
            return;
        }
        foreach ($this->factory->tenant('vm_mailboxes', $ctx)->where(['extension_id' => $extensionId]) as $row) {
            $this->factory->tenant('vm_mailboxes', $ctx)->update((string) $row['id'], ['enabled' => 0]);
        }
        $this->applyState->markPending();
    }

    public function enabledMailboxes(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $slug = (string) $tenant['slug'];
            foreach ($this->factory->tenant('vm_mailboxes', $ctx)->where(['enabled' => 1]) as $row) {
                $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $row['extension_id']);
                if ($ext === null) {
                    continue;
                }
                $out[] = [
                    'tenant_id' => (string) $tenant['id'],
                    'tenant_slug' => $slug,
                    'extension_id' => (string) $row['extension_id'],
                    'number' => (string) $ext['number'],
                    'pin' => (string) ($row['pin'] ?? '0000'),
                    'display_name' => (string) ($ext['display_name'] ?? $ext['number']),
                    'max_messages' => (int) ($row['max_messages'] ?? self::DEFAULT_MAX_MESSAGES),
                    'max_message_secs' => (int) ($row['max_message_secs'] ?? self::DEFAULT_MAX_MESSAGE_SECS),
                    'options' => $this->decodeOptions($row),
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function requireMailbox(string $id, bool $write = false): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('vm_mailboxes', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('Mailbox not found');
        }
        if ($write) {
            $this->access->assertMailboxWrite($row);
        } elseif (!$this->access->canAccessMailbox($row)) {
            throw new NotFoundException('Mailbox not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function publicRow(array $row): array
    {
        $ctx = $this->current->requireTenant();
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $row['extension_id']);

        return [
            'id' => $row['id'],
            'extension_id' => $row['extension_id'],
            'extension_number' => $ext['number'] ?? null,
            'extension_name' => $ext['display_name'] ?? null,
            'enabled' => (int) ($row['enabled'] ?? 0) === 1,
            'pin_set' => trim((string) ($row['pin'] ?? '')) !== '',
            'email_mode' => (string) ($row['email_mode'] ?? 'off'),
            'attach_format' => (string) ($row['attach_format'] ?? 'wav'),
            'retain_policy' => (string) ($row['retain_policy'] ?? 'keep'),
            'email_to' => $this->decodeEmails($row),
            'max_messages' => (int) ($row['max_messages'] ?? self::DEFAULT_MAX_MESSAGES),
            'max_message_secs' => (int) ($row['max_message_secs'] ?? self::DEFAULT_MAX_MESSAGE_SECS),
            'max_storage_bytes' => (int) ($row['max_storage_bytes'] ?? 0),
            'bytes_used' => (int) ($row['bytes_used'] ?? 0),
            'transcribe' => (int) ($row['transcribe'] ?? 0) === 1,
            'options' => $this->decodeOptions($row),
            'timezone' => $row['timezone'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeOptions(array $row): array
    {
        $raw = (string) ($row['options_json'] ?? '');
        if ($raw === '') {
            return self::DEFAULT_OPTIONS;
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::DEFAULT_OPTIONS;
        }

        return is_array($decoded) ? array_merge(self::DEFAULT_OPTIONS, $decoded) : self::DEFAULT_OPTIONS;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function decodeEmails(array $row): array
    {
        $raw = (string) ($row['email_to'] ?? '[]');
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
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

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function normalizeEmailList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,;]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $email) {
            $email = strtolower(trim((string) $email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[] = $email;
            }
        }

        return array_values(array_unique($out));
    }

    private function normalizePin(mixed $pin): string
    {
        $pin = preg_replace('/\D+/', '', (string) $pin) ?? '';
        if ($pin === '') {
            return '0000';
        }

        return substr($pin, 0, 32);
    }

    private function tenantStorageCapBytes(TenantContext $ctx): int
    {
        $license = $this->tenants->license($ctx->tenantId());
        $mb = max(1, (int) ($license['voicemail_max_mb'] ?? TenantSip::DEFAULT_VOICEMAIL_MAX_MB));

        return $mb * 1024 * 1024;
    }
}
