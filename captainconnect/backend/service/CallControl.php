<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Call control for apps: start a call from an extension, list live calls, hang up, transfer,
 * record, send keypad tones, and listen / whisper / barge in from a supervisor's phone.
 * Every action first checks that the call belongs to the app's organization.
 */
final class CallControl
{
    public const SPY_MODES = ['listen' => 'qE', 'whisper' => 'qEw', 'barge' => 'qEB'];

    public function __construct(
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
        private readonly RecordsFactory $factory,
    ) {
    }

    /**
     * Rings the extension's phone; when it is answered the number is dialled as if typed on that phone
     * (same calling rules, caller ID and recording).
     *
     * @return array{status: string, from: string, to: string}
     */
    public function dial(TenantContext $ctx, string $from, string $to): array
    {
        $from = trim($from);
        $to = preg_replace('/[\s().-]/', '', trim($to)) ?? '';
        $errors = [];
        if (preg_match('/^\d{2,8}$/', $from) !== 1 || $this->extension($ctx, $from) === null) {
            $errors['from'][] = 'Use an extension number of this organization, for example 1001.';
        }
        if (preg_match('/^\+?[0-9*#]{2,32}$/', $to) !== 1) {
            $errors['to'][] = 'Use a phone number or extension, digits only (a leading + is fine).';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        [$slug, $domain] = $this->names($ctx);
        $ok = $this->ami->originateDialplan([
            'channel' => 'PJSIP/' . EndpointName::registerId(EndpointName::authUsername($from, 1), $domain),
            'context' => EndpointName::fromInternal($slug),
            'exten' => $to,
            'priority' => '1',
            'timeout' => 30000,
            'account' => (string) $ctx->tenantId(),
            'callerid' => '"Call ' . $to . '" <' . $to . '>',
        ]);
        if (!$ok) {
            throw new ConflictException('The phone system did not accept the call. Check that extension ' . $from . ' has a registered phone.');
        }

        return ['status' => 'ringing', 'from' => $from, 'to' => $to];
    }

    /**
     * Live calls of this organization, one entry per call with its legs.
     *
     * @return list<array<string, mixed>>
     */
    public function live(TenantContext $ctx): array
    {
        $calls = [];
        foreach ($this->channels($ctx) as $c) {
            $id = (string) $c['linkedid'];
            $calls[$id] ??= ['call_id' => $id, 'legs' => []];
            $calls[$id]['legs'][] = [
                'leg_id' => (string) $c['uniqueid'],
                'extension' => EventCatalog::extension((string) $c['channel']),
                'caller' => (string) $c['caller_number'],
                'connected' => (string) $c['connected_number'],
                'state' => strtolower((string) $c['state']),
                'seconds' => (int) $c['duration'],
            ];
        }

        return array_values($calls);
    }

    public function hangup(TenantContext $ctx, string $callId, ?string $legId): int
    {
        $n = 0;
        foreach ($this->legs($ctx, $callId, $legId) as $c) {
            $n += $this->ami->action('Hangup', ['Channel' => (string) $c['channel'], 'Cause' => '16']) ? 1 : 0;
        }

        return $n;
    }

    /** Blind transfer: moves the caller (or the given leg) to a number, the other side hangs up. */
    public function transfer(TenantContext $ctx, string $callId, string $to, ?string $legId): void
    {
        $to = trim($to);
        if (preg_match('/^\+?[0-9*#]{2,32}$/', $to) !== 1) {
            throw new ValidationException(['to' => ['Use an extension, ring group, queue, parking number or phone number.']]);
        }
        $leg = $this->leg($ctx, $callId, $legId);
        [$slug] = $this->names($ctx);
        if (!$this->ami->redirect((string) $leg['channel'], EndpointName::transfer($slug), $to)) {
            throw new ConflictException('The phone system could not transfer the call.');
        }
    }

    /** Starts or stops recording; recordings appear in Recordings and on the call record. */
    public function record(TenantContext $ctx, string $callId, bool $start): void
    {
        $leg = $this->leg($ctx, $callId, null);
        $chan = (string) $leg['channel'];
        if (!$start) {
            $this->ami->action('StopMixMonitor', ['Channel' => $chan]);

            return;
        }
        $dir = '/var/lib/captainpbx/tenants/' . $ctx->tenantId() . '/recordings/' . gmdate('Y/m');
        $base = $dir . '/' . preg_replace('/[^0-9.]/', '', $callId);
        $ok = $this->ami->action('MixMonitor', [
            'Channel' => $chan,
            'File' => $base . '.wav',
            'Options' => 'br(' . $base . '-in.wav)t(' . $base . '-out.wav)',
        ]);
        if (!$ok) {
            throw new ConflictException('The phone system could not start recording.');
        }
        $this->ami->setVar($chan, 'CHANNEL(userfield)', 'rec=1');
    }

    /** Plays keypad tones into the call (for example to work a menu on the far side). */
    public function dtmf(TenantContext $ctx, string $callId, string $digits, ?string $legId): void
    {
        if (preg_match('/^[0-9*#A-D]{1,32}$/', $digits) !== 1) {
            throw new ValidationException(['digits' => ['Use keypad digits 0-9, * and #, up to 32.']]);
        }
        $leg = $this->leg($ctx, $callId, $legId);
        foreach (str_split($digits) as $d) {
            $this->ami->action('PlayDTMF', ['Channel' => (string) $leg['channel'], 'Digit' => $d, 'Duration' => '200']);
        }
    }

    /** Rings a supervisor's extension; when answered they listen to, whisper to or join the call. */
    public function spy(TenantContext $ctx, string $callId, string $supervisor, string $mode, ?string $legId): void
    {
        if (!isset(self::SPY_MODES[$mode])) {
            throw new ValidationException(['mode' => ['Choose listen, whisper or barge.']]);
        }
        if (preg_match('/^\d{2,8}$/', $supervisor) !== 1 || $this->extension($ctx, $supervisor) === null) {
            throw new ValidationException(['supervisor' => ['Use an extension number of this organization.']]);
        }
        $legs = $this->legs($ctx, $callId, $legId);
        $target = null;
        foreach ($legs as $c) {
            if (EventCatalog::extension((string) $c['channel']) !== null) {
                $target = $c;
                break;
            }
        }
        $target ??= $legs[0];
        [, $domain] = $this->names($ctx);
        $ok = $this->ami->originateApplication([
            'channel' => 'PJSIP/' . EndpointName::registerId(EndpointName::authUsername($supervisor, 1), $domain),
            'application' => 'ChanSpy',
            'data' => (string) $target['channel'] . ',' . self::SPY_MODES[$mode],
            'callerid' => '"' . ucfirst($mode) . '" <' . (string) ($target['caller_number'] ?? '') . '>',
            'timeout' => 30000,
        ]);
        if (!$ok) {
            throw new ConflictException('The phone system did not ring the supervisor.');
        }
    }

    /**
     * The main channel of a live call (the caller's side), for live audio.
     *
     * @return array{channel: string, caller: string, exten: string}
     */
    public function channelOf(TenantContext $ctx, string $callId): array
    {
        $c = $this->leg($ctx, $callId, null);

        return ['channel' => (string) $c['channel'], 'caller' => (string) $c['caller_number'], 'exten' => (string) $c['exten']];
    }

    /** @return array<string, mixed> */
    private function leg(TenantContext $ctx, string $callId, ?string $legId): array
    {
        $legs = $this->legs($ctx, $callId, $legId);
        if ($legId === null || $legId === '') {
            foreach ($legs as $c) {
                if ((string) $c['uniqueid'] === $callId) {
                    return $c;
                }
            }
        }

        return $legs[0];
    }

    /** @return non-empty-list<array<string, mixed>> */
    private function legs(TenantContext $ctx, string $callId, ?string $legId): array
    {
        $out = [];
        foreach ($this->channels($ctx) as $c) {
            if ((string) $c['linkedid'] !== $callId) {
                continue;
            }
            if ($legId !== null && $legId !== '' && (string) $c['uniqueid'] !== $legId) {
                continue;
            }
            $out[] = $c;
        }
        if ($out === []) {
            throw new NotFoundException('No live call with this call_id (it may have ended).');
        }

        return $out;
    }

    /**
     * Channels of calls that touch this organization: a call belongs to it when any of its legs
     * is one of its phones or runs in its dialplan.
     *
     * @return list<array<string, mixed>>
     */
    private function channels(TenantContext $ctx): array
    {
        [$slug, $domain] = $this->names($ctx);
        $all = $this->ami->coreShowChannels();
        $mine = [];
        foreach ($all as $c) {
            $chan = (string) $c['channel'];
            $context = (string) $c['context'];
            if (str_contains($chan, '@' . $domain . '-') || str_starts_with($context, 'tenant-' . $slug . '-') || str_starts_with($context, 'cx-' . $slug . '-')) {
                $mine[(string) ($c['linkedid'] ?? '')] = true;
            }
        }
        unset($mine['']);

        return array_values(array_filter(
            $all,
            static fn (array $c): bool => isset($mine[(string) ($c['linkedid'] ?? '')]) && !str_starts_with((string) $c['channel'], 'Local/'),
        ));
    }

    private function extension(TenantContext $ctx, string $number): ?array
    {
        return $this->factory->tenant('extensions_extensions', $ctx)->where(['number' => $number])[0] ?? null;
    }

    /** @return array{0: string, 1: string} slug and SIP domain */
    private function names(TenantContext $ctx): array
    {
        $slug = (string) $this->tenants->slug((string) $ctx->tenantId());
        $domain = (string) $this->tenants->sipDomain((string) $ctx->tenantId());
        if ($slug === '' || $domain === '') {
            throw new NotFoundException('Organization not found');
        }

        return [$slug, $domain];
    }
}
