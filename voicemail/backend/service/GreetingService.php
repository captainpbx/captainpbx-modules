<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Media\MediaConvert;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Personal mailbox greetings (unavailable / busy / name / temporary). */
final class GreetingService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly VoicemailAccess $access,
        private readonly MailboxService $mailboxes,
        private readonly VoicemailStorage $storage,
        private readonly MediaConvert $convert,
        private readonly SystemAgent $agent,
        private readonly FeatureCodeRegistry $features,
        private readonly AppLogger $log,
        private readonly string $environment = 'prod',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function listOwn(bool $refresh = true): array
    {
        $mailbox = $this->requireOwnMailbox();

        return $this->payload($mailbox, '/api/v1/voicemail/mailbox/greetings', $refresh);
    }

    /**
     * @return array<string, mixed>
     */
    public function listForMailbox(string $mailboxId, bool $refresh = true): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');
        $mailbox = $this->mailboxes->requireMailbox($mailboxId);

        return $this->payload($mailbox, '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings', $refresh);
    }

    /**
     * @return array{path: string, filename: string, mime: string}
     */
    public function streamOwn(string $slot): array
    {
        return $this->streamFor($this->requireOwnMailbox(), $slot, false);
    }

    /**
     * @return array{path: string, filename: string, mime: string}
     */
    public function streamForMailbox(string $mailboxId, string $slot): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.read');

        return $this->streamFor($this->mailboxes->requireMailbox($mailboxId), $slot, false);
    }

    /**
     * @return array<string, mixed>
     */
    public function uploadOwn(string $slot, mixed $file, mixed $source = 'upload'): array
    {
        $mailbox = $this->requireOwnMailbox();
        $this->access->assertGreetingWrite($mailbox);
        $this->storeUpload($mailbox, $slot, $file, $source);

        return $this->payload($mailbox, '/api/v1/voicemail/mailbox/greetings', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function uploadForMailbox(string $mailboxId, string $slot, mixed $file, mixed $source = 'upload'): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.write');
        $mailbox = $this->mailboxes->requireMailbox($mailboxId, true);
        $this->storeUpload($mailbox, $slot, $file, $source);

        return $this->payload($mailbox, '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteOwn(string $slot): array
    {
        $mailbox = $this->requireOwnMailbox();
        $this->access->assertGreetingWrite($mailbox);
        $this->clearSlot($mailbox, $slot);

        return $this->payload($mailbox, '/api/v1/voicemail/mailbox/greetings', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteForMailbox(string $mailboxId, string $slot): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.mailboxes.write');
        $mailbox = $this->mailboxes->requireMailbox($mailboxId, true);
        $this->clearSlot($mailbox, $slot);

        return $this->payload($mailbox, '/api/v1/voicemail/mailboxes/' . $mailboxId . '/greetings', false);
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array<string, mixed>
     */
    private function payload(array $mailbox, string $basePath, bool $refresh): array
    {
        if ($refresh) {
            $this->reconcileFromSpool($mailbox);
        }
        $slots = [];
        foreach (array_keys(VoicemailStorage::GREETING_SLOTS) as $slot) {
            $slots[] = $this->publicSlot($mailbox, $slot, $basePath);
        }
        $temporary = $this->slotRow($mailbox, 'temporary');

        return [
            'greetings' => $slots,
            'temporary_active' => $temporary !== null && $this->captainFile($mailbox, 'temporary') !== null,
            'record_hint' => $this->recordHint(),
        ];
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array<string, mixed>
     */
    private function publicSlot(array $mailbox, string $slot, string $basePath): array
    {
        $this->assertSlot($slot);
        $row = $this->slotRow($mailbox, $slot);
        $path = $this->captainFile($mailbox, $slot);
        $recorded = $path !== null;
        $source = is_array($row) ? (string) ($row['source'] ?? '') : '';
        if (!in_array($source, ['phone', 'upload', 'record'], true)) {
            $source = $recorded ? 'phone' : '';
        }

        return [
            'slot' => $slot,
            'asterisk_file' => VoicemailStorage::GREETING_SLOTS[$slot] . '.wav',
            'recorded' => $recorded,
            'source' => $recorded ? $source : null,
            'bytes' => $recorded ? (int) ($row['bytes'] ?? filesize($path) ?: 0) : 0,
            'duration_ms' => $recorded ? (int) ($row['duration_ms'] ?? 0) : 0,
            'updated_at' => $recorded ? ($row['updated_at'] ?? null) : null,
            'audio_url' => $recorded ? $basePath . '/' . $slot . '/audio' : null,
        ];
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array{path: string, filename: string, mime: string}
     */
    private function streamFor(array $mailbox, string $slot, bool $refresh): array
    {
        $this->assertSlot($slot);
        if ($refresh) {
            $this->reconcileFromSpool($mailbox);
        }
        $path = $this->captainFile($mailbox, $slot);
        if ($path === null) {
            $this->reconcileFromSpool($mailbox);
            $path = $this->captainFile($mailbox, $slot);
        }
        if ($path === null) {
            throw new NotFoundException('Greeting not found');
        }

        return [
            'path' => $path,
            'filename' => $slot . '.wav',
            'mime' => 'audio/wav',
        ];
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function storeUpload(array $mailbox, string $slot, mixed $file, mixed $source = 'upload'): void
    {
        $this->assertSlot($slot);
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new ValidationException(['file' => ['required']]);
        }
        $origin = $this->webSource($source);
        $ext = strtolower($file->getClientOriginalExtension() ?: 'wav');
        $this->convert->assertAllowedExtension($ext);
        $ctx = $this->current->requireTenant();
        $tenantId = $ctx->tenantId();
        $extensionId = (string) $mailbox['extension_id'];
        $dir = $this->storage->ensureGreetingsDir($tenantId, $extensionId);
        $uploadName = 'upload-' . $slot . '.' . $ext;
        $file->move($dir, $uploadName);
        $src = $dir . '/' . $uploadName;
        $target = $dir . '/' . $slot . '.wav';
        $meta = $this->convert->toWav($src, $target);
        if ($src !== $target && is_file($src)) {
            @unlink($src);
        }
        if (!is_file($target)) {
            throw new ValidationException(['file' => ['store_failed']]);
        }
        $bytes = (int) ($meta['bytes'] ?? (filesize($target) ?: 0));
        $duration = $this->wavDurationMs($target);
        $this->publishToSpool($target, $mailbox, $slot);
        $this->upsertRow($mailbox, $slot, $bytes, $duration, $origin);
        $this->log->info('Voicemail', 'greeting.upload', 'Saved ' . $slot . ' greeting (' . $origin . ')');
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function clearSlot(array $mailbox, string $slot): void
    {
        $this->assertSlot($slot);
        $this->deleteFromSpool($mailbox, $slot);
        $path = $this->captainFile($mailbox, $slot);
        if ($path !== null) {
            @unlink($path);
        }
        $row = $this->slotRow($mailbox, $slot);
        if ($row !== null) {
            $this->factory->tenant('vm_greetings', $this->current->requireTenant())->delete((string) $row['id']);
        }
        $this->log->info('Voicemail', 'greeting.delete', 'Cleared ' . $slot . ' greeting');
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function reconcileFromSpool(array $mailbox): void
    {
        $ctx = $this->current->requireTenant();
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        if ($slug === '') {
            return;
        }
        $number = $this->extensionNumber($mailbox);
        $tenantId = $ctx->tenantId();
        $extensionId = (string) $mailbox['extension_id'];
        foreach (VoicemailStorage::GREETING_SLOTS as $slot => $asteriskSlot) {
            $spool = $this->storage->asteriskSpoolGreeting($slug, $number, $asteriskSlot);
            if ($spool === null) {
                continue;
            }
            $dir = $this->storage->ensureGreetingsDir($tenantId, $extensionId);
            $target = $dir . '/' . $slot . '.wav';
            $spoolMtime = (int) (@filemtime($spool) ?: 0);
            $captainMtime = @is_file($target) ? (int) (@filemtime($target) ?: 0) : 0;
            $fromPhone = $captainMtime === 0 || $spoolMtime > $captainMtime + 2;
            if ($fromPhone) {
                @copy($spool, $target);
            }
            if (!@is_file($target)) {
                continue;
            }
            $bytes = (int) (filesize($target) ?: 0);
            $duration = $this->wavDurationMs($target);
            $existing = $this->slotRow($mailbox, $slot);
            $prev = is_array($existing) ? (string) ($existing['source'] ?? '') : '';
            $source = $fromPhone
                ? 'phone'
                : (in_array($prev, ['upload', 'record'], true) ? $prev : 'phone');
            $this->upsertRow($mailbox, $slot, $bytes, $duration, $source);
        }
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function publishToSpool(string $captainWav, array $mailbox, string $slot): void
    {
        $ctx = $this->current->requireTenant();
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $number = $this->extensionNumber($mailbox);
        $asteriskSlot = VoicemailStorage::GREETING_SLOTS[$slot];
        $dest = $this->storage->asteriskSpoolMailbox($slug, $number) . '/' . $asteriskSlot . '.wav';
        if ($this->environment === 'test') {
            $dir = dirname($dest);
            if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new ValidationException(['file' => ['publish_failed']]);
            }
            if (!@copy($captainWav, $dest) && !is_file($dest)) {
                throw new ValidationException(['file' => ['publish_failed']]);
            }

            return;
        }
        if (!$this->agent->available()) {
            throw new ValidationException(['file' => ['publish_unavailable']]);
        }
        $result = $this->agent->call('voicemail.greeting.publish', [
            'src' => $captainWav,
            'context' => $this->storage->asteriskContext($slug),
            'mailbox' => $number,
            'slot' => $asteriskSlot,
        ]);
        if (!$result->ok) {
            throw new ValidationException(['file' => ['publish_failed']]);
        }
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function deleteFromSpool(array $mailbox, string $slot): void
    {
        $ctx = $this->current->requireTenant();
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $number = $this->extensionNumber($mailbox);
        $asteriskSlot = VoicemailStorage::GREETING_SLOTS[$slot];
        if ($this->environment === 'test') {
            $spool = $this->storage->asteriskSpoolGreeting($slug, $number, $asteriskSlot);
            if ($spool !== null) {
                @unlink($spool);
            }

            return;
        }
        if (!$this->agent->available()) {
            throw new ValidationException(['file' => ['publish_unavailable']]);
        }
        $result = $this->agent->call('voicemail.greeting.delete', [
            'context' => $this->storage->asteriskContext($slug),
            'mailbox' => $number,
            'slot' => $asteriskSlot,
        ]);
        if (!$result->ok) {
            throw new ValidationException(['file' => ['publish_failed']]);
        }
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function upsertRow(array $mailbox, string $slot, int $bytes, int $durationMs, string $source): void
    {
        $ctx = $this->current->requireTenant();
        $rel = $this->storage->greetingRelpath((string) $mailbox['extension_id'], $slot);
        $existing = $this->slotRow($mailbox, $slot);
        $data = [
            'mailbox_id' => (string) $mailbox['id'],
            'slot' => $slot,
            'bytes' => $bytes,
            'duration_ms' => $durationMs,
            'source' => $source,
            'audio_relpath' => $rel,
        ];
        if ($existing === null) {
            $this->factory->tenant('vm_greetings', $ctx)->insert($data);
        } else {
            $this->factory->tenant('vm_greetings', $ctx)->update((string) $existing['id'], $data);
        }
    }

    /**
     * @param array<string, mixed> $mailbox
     * @return array<string, mixed>|null
     */
    private function slotRow(array $mailbox, string $slot): ?array
    {
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('vm_greetings', $ctx)->where([
            'mailbox_id' => (string) $mailbox['id'],
            'slot' => $slot,
        ]);

        return $rows[0] ?? null;
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function captainFile(array $mailbox, string $slot): ?string
    {
        $tenantId = $this->current->requireTenant()->tenantId();
        $rel = $this->storage->greetingRelpath((string) $mailbox['extension_id'], $slot);
        try {
            $path = $this->storage->absolutePath($tenantId, $rel);
        } catch (\RuntimeException) {
            return null;
        }

        return @is_file($path) ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireOwnMailbox(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'voicemail.messages.read');
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('vm_mailboxes', $ctx)->all() as $row) {
            if ((int) ($row['enabled'] ?? 0) !== 1) {
                continue;
            }
            if ($this->access->canAccessMailbox($row, true)) {
                return $row;
            }
        }

        throw new NotFoundException('Mailbox not found');
    }

    /**
     * @param array<string, mixed> $mailbox
     */
    private function extensionNumber(array $mailbox): string
    {
        $ctx = $this->current->requireTenant();
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $mailbox['extension_id']);
        if ($ext === null) {
            throw new NotFoundException('Mailbox not found');
        }

        return (string) $ext['number'];
    }

    /**
     * @return array{code: string, enabled: bool}
     */
    private function recordHint(): array
    {
        $ctx = $this->current->requireTenant();
        foreach ($this->features->resolve($ctx) as $code) {
            if ($code->id === 'voicemail.check') {
                return [
                    'code' => $code->pattern,
                    'enabled' => $code->enabled,
                ];
            }
        }

        return ['code' => '*97', 'enabled' => true];
    }

    private function webSource(mixed $source): string
    {
        $value = strtolower(trim((string) $source));

        return in_array($value, ['upload', 'record'], true) ? $value : 'upload';
    }

    private function assertSlot(string $slot): void
    {
        if (!isset(VoicemailStorage::GREETING_SLOTS[$slot])) {
            throw new NotFoundException('Greeting not found');
        }
    }

    private function wavDurationMs(string $path): int
    {
        $size = @filesize($path);
        if (!is_int($size) || $size < 44) {
            return 0;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return 0;
        }
        $header = fread($fh, 44);
        fclose($fh);
        if (!is_string($header) || strlen($header) < 44 || !str_starts_with($header, 'RIFF')) {
            return (int) round((($size - 44) / 16000) * 1000);
        }
        $rate = unpack('V', substr($header, 24, 4));
        $channels = unpack('v', substr($header, 22, 2));
        $bits = unpack('v', substr($header, 34, 2));
        $dataSize = unpack('V', substr($header, 40, 4));
        $sampleRate = is_array($rate) ? (int) ($rate[1] ?? 8000) : 8000;
        $ch = is_array($channels) ? (int) ($channels[1] ?? 1) : 1;
        $bit = is_array($bits) ? (int) ($bits[1] ?? 16) : 16;
        $payload = is_array($dataSize) ? (int) ($dataSize[1] ?? ($size - 44)) : ($size - 44);
        $bytesPerSec = max(1, $sampleRate * max(1, $ch) * max(1, intdiv($bit, 8)));

        return (int) round(($payload / $bytesPerSec) * 1000);
    }
}
