<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Service;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Events\AmiHotFanout;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;

/**
 * Hot AMI → portal Favorites only. Desk SIP BLF is Asterisk hints
 * (Custom:captain-call-*) - this class must not do SQL or Redis on the
 * PJSIP DeviceStateChange flood.
 */
final class CallBlfHotFanout implements AmiHotFanout
{
    private const CALL_PREFIX = 'Custom:captain-call-';

    /** @var array<string, array{tenant_id: string, extension_id: string, number: string}> */
    private array $bySlugNumber = [];

    /** @var array<string, string> tenantId:extensionId => last talk */
    private array $lastTalk = [];

    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly PresenceBus $bus,
    ) {
    }

    public function handle(string $eventName, array $headers): void
    {
        if (strcasecmp(trim($eventName), 'DeviceStateChange') !== 0) {
            return;
        }
        $device = $headers['Device'] ?? '';
        if (!is_string($device) || !str_starts_with($device, self::CALL_PREFIX)) {
            return;
        }
        $parsed = EndpointName::parseCallStateDevice($device);
        if ($parsed === null) {
            return;
        }
        $talk = $this->talkFromAmi((string) ($headers['State'] ?? ''));
        $loc = $this->locate($parsed['slug'], $parsed['number']);
        if ($loc === null) {
            return;
        }
        $key = $loc['tenant_id'] . ':' . $loc['extension_id'];
        if (($this->lastTalk[$key] ?? '') === $talk) {
            return;
        }
        $this->lastTalk[$key] = $talk;
        $base = $this->bus->cached($loc['tenant_id'], $loc['extension_id']) ?? [
            'tenant_id' => $loc['tenant_id'],
            'extension_id' => $loc['extension_id'],
            'number' => $loc['number'],
            'state' => 'available',
            'custom_label' => null,
            'note' => null,
            'source' => 'system',
            'talk' => 'idle',
        ];
        $declaredState = ($base['source'] ?? '') === 'call'
            ? (string) ($base['declared_state'] ?? 'available')
            : (string) ($base['state'] ?? 'available');
        $declaredSource = ($base['source'] ?? '') === 'call'
            ? (string) ($base['declared_source'] ?? 'system')
            : (string) ($base['source'] ?? 'system');
        if ($talk === 'idle') {
            $snap = $base;
            $snap['talk'] = 'idle';
            $snap['state'] = $declaredState !== '' ? $declaredState : 'available';
            $snap['source'] = $declaredSource !== '' ? $declaredSource : 'system';
            unset($snap['declared_state'], $snap['declared_source']);
        } else {
            $snap = $base;
            $snap['declared_state'] = $declaredState !== '' ? $declaredState : 'available';
            $snap['declared_source'] = $declaredSource !== '' ? $declaredSource : 'system';
            $snap['talk'] = $talk;
            // Presence "busy" for any live call; talk alone distinguishes ring vs answered.
            $snap['state'] = 'busy';
            $snap['source'] = 'call';
        }
        $snap['topic'] = 'presence.update';
        $snap['tenant_id'] = $loc['tenant_id'];
        $snap['extension_id'] = $loc['extension_id'];
        $snap['number'] = $loc['number'];
        $this->bus->publish($loc['tenant_id'], $snap);
    }

    /**
     * @return array{tenant_id: string, extension_id: string, number: string}|null
     */
    private function locate(string $slug, string $number): ?array
    {
        $key = $slug . ':' . $number;
        if (isset($this->bySlugNumber[$key])) {
            return $this->bySlugNumber[$key];
        }
        $tenantId = $this->tenants->idBySlugOrDomain($slug);
        if ($tenantId === null) {
            return null;
        }
        $extensionId = $this->extensions->idByNumber($tenantId, $number);
        if ($extensionId === null || $extensionId === '') {
            return null;
        }
        $row = [
            'tenant_id' => $tenantId,
            'extension_id' => strtoupper($extensionId),
            'number' => $number,
        ];
        $this->bySlugNumber[$key] = $row;

        return $row;
    }

    private function talkFromAmi(string $state): string
    {
        $norm = str_replace([' ', '-'], '', strtoupper(trim($state)));

        return match ($norm) {
            'RINGING' => 'ringing',
            // RINGINUSE = already on a call (second leg ringing) → solid in-call, not blink.
            'INUSE', 'RINGINUSE', 'BUSY' => 'inuse',
            'ONHOLD' => 'hold',
            default => 'idle',
        };
    }
}
