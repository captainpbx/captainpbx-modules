<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Config\UserDialplanPush;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\CaptainCore\Telephony\ExtensionSelfService;
use CaptainPbx\CaptainCore\Presence\PresenceBlfMirror;
use CaptainPbx\CaptainCore\Presence\PresenceBus;
use CaptainPbx\CaptainCore\Presence\PresenceTelephony;

final class ExtensionSelfServiceStore implements ExtensionSelfService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly UserExtensionScope $scope,
        private readonly ApplyState $applyState,
        private readonly DeviceDirectory $devices,
        private readonly UserDialplanPush $dialplanPush,
        private readonly TenantLookup $tenants,
        private readonly PresenceTelephony $telephony,
        private readonly PresenceBlfMirror $presenceBlf,
        private readonly PresenceBus $presenceBus,
    ) {
    }

    public function snapshot(string $userId): ?array
    {
        $row = $this->ownedRow($userId);
        if ($row === null) {
            return null;
        }

        return $this->publicFeatures($row);
    }

    public function updateFeatures(string $userId, array $payload): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'extensions.self.write');
        $row = $this->ownedRow($userId);
        if ($row === null) {
            throw new NotFoundException('Extension not found');
        }
        $this->scope->assertOwnsExtension($userId, (string) $row['id']);
        $wasDnd = (int) ($row['dnd'] ?? 0) === 1;
        $patch = [
            'dnd' => $this->boolVal($payload['dnd'] ?? $row['dnd'] ?? false) ? 1 : 0,
            'call_waiting' => $this->boolVal($payload['call_waiting'] ?? $row['call_waiting'] ?? true) ? 1 : 0,
            'fwd_always' => $this->optionalString($payload, $row, 'fwd_always'),
            'fwd_busy' => $this->optionalString($payload, $row, 'fwd_busy'),
            'fwd_noanswer' => $this->optionalString($payload, $row, 'fwd_noanswer'),
            'fwd_unavailable' => $this->optionalString($payload, $row, 'fwd_unavailable'),
            'fmfm_enabled' => $this->boolVal($payload['fmfm_enabled'] ?? $row['fmfm_enabled'] ?? false) ? 1 : 0,
            'fmfm_strategy' => $this->normalizeFmfmStrategy($payload['fmfm_strategy'] ?? $row['fmfm_strategy'] ?? 'hunt'),
            'fmfm_list' => $this->normalizeFmfmList(
                $this->optionalString($payload, $row, 'fmfm_list'),
                (string) ($row['number'] ?? ''),
            ),
            'device_ring_mode' => $this->normalizeRingMode(
                $payload['device_ring_mode'] ?? $row['device_ring_mode'] ?? 'together',
            ),
            'device_ring_delay' => $this->normalizeRingDelay(
                $payload['device_ring_delay'] ?? $row['device_ring_delay'] ?? 5,
            ),
        ];
        $ownedDevices = $this->deviceRows($row);
        $patch['device_ring_order'] = $this->normalizeOwnedRingOrder(
            $payload['device_ring_order'] ?? $row['device_ring_order'] ?? '',
            $ownedDevices,
        );
        foreach (['fwd_always', 'fwd_busy', 'fwd_noanswer', 'fwd_unavailable'] as $key) {
            if ($patch[$key] !== '' && !preg_match('/^[0-9]{3,15}$/', $patch[$key])) {
                throw new ValidationException([$key => ['format']]);
            }
        }
        if ($patch['fmfm_enabled'] === 1 && $patch['fmfm_list'] === '') {
            throw new ValidationException(['fmfm_list' => ['required']]);
        }
        $ctx = $this->current->requireTenant();
        $this->factory->tenant('extensions_extensions', $ctx)->update((string) $row['id'], $patch);
        $nowDnd = (int) ($patch['dnd'] ?? 0) === 1;
        if ($wasDnd !== $nowDnd) {
            $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
            $number = (string) ($row['number'] ?? '');
            $extId = (string) $row['id'];
            if ($slug !== '' && $number !== '') {
                $this->telephony->publishDeviceState($slug, $number, $nowDnd ? 'dnd' : 'available');
            }
            $this->presenceBlf->mirrorAfterFeatureChange($ctx->tenantId(), $extId, $number, $nowDnd);
            $this->presenceBus->fanout($ctx->tenantId(), [
                'topic' => 'extension.features',
                'tenant_id' => $ctx->tenantId(),
                'extension_id' => $extId,
                'number' => $number,
                'dnd' => $nowDnd,
                'fwd_always' => (string) ($patch['fwd_always'] ?? $row['fwd_always'] ?? ''),
            ]);
        }
        if (!$this->dialplanPush->push()) {
            $this->applyState->markPending();
        }
        $fresh = $this->factory->tenant('extensions_extensions', $ctx)->find((string) $row['id']);

        return $this->publicFeatures($fresh ?? $row);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ownedRow(string $userId): ?array
    {
        $ids = $this->scope->linkedExtensionIds($userId);
        if ($ids === []) {
            return null;
        }
        $ctx = $this->current->requireTenant();
        $row = $this->factory->tenant('extensions_extensions', $ctx)->find($ids[0]);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicFeatures(array $row): array
    {
        $devices = $this->deviceRows($row);
        $registered = false;
        foreach ($devices as $device) {
            if (!empty($device['registered'])) {
                $registered = true;
                break;
            }
        }

        return [
            'id' => (string) $row['id'],
            'number' => (string) $row['number'],
            'display_name' => (string) ($row['display_name'] ?? ''),
            'dnd' => (int) ($row['dnd'] ?? 0) === 1,
            'call_waiting' => (int) ($row['call_waiting'] ?? 1) === 1,
            'fwd_always' => (string) ($row['fwd_always'] ?? ''),
            'fwd_busy' => (string) ($row['fwd_busy'] ?? ''),
            'fwd_noanswer' => (string) ($row['fwd_noanswer'] ?? ''),
            'fwd_unavailable' => (string) ($row['fwd_unavailable'] ?? ''),
            'fmfm_enabled' => (int) ($row['fmfm_enabled'] ?? 0) === 1,
            'fmfm_strategy' => $this->normalizeFmfmStrategy($row['fmfm_strategy'] ?? 'hunt'),
            'fmfm_list' => trim((string) ($row['fmfm_list'] ?? '')),
            'device_ring_mode' => $this->normalizeRingMode($row['device_ring_mode'] ?? 'together'),
            'device_ring_order' => $this->ringOrderIds(
                $this->normalizeOwnedRingOrder($row['device_ring_order'] ?? '', $devices),
            ),
            'device_ring_delay' => $this->normalizeRingDelay($row['device_ring_delay'] ?? 5),
            'devices' => $devices,
            'registered' => $registered,
        ];
    }

    private function normalizeFmfmStrategy(mixed $value): string
    {
        return strtolower(trim((string) $value)) === 'ringall' ? 'ringall' : 'hunt';
    }

    private function normalizeFmfmList(string $raw, string $selfNumber): string
    {
        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '' || $part === $selfNumber || !preg_match('/^[0-9]{3,8}$/', $part)) {
                continue;
            }
            if (!in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return implode(',', $out);
    }

    private function normalizeRingMode(mixed $value): string
    {
        return strtolower(trim((string) $value)) === 'ordered' ? 'ordered' : 'together';
    }

    private function normalizeRingDelay(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 5;
        }

        return max(2, min(15, (int) $value));
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{id: string, type: string, label: string, registered: bool, sip_username: string}>
     */
    private function deviceRows(array $row): array
    {
        $out = [];
        foreach ($this->devices->forExtension((string) $row['id']) as $device) {
            $id = (string) ($device['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'type' => (string) ($device['type'] ?? 'desk_phone'),
                'label' => trim((string) ($device['label'] ?? '')),
                'registered' => !empty($device['registered']),
                'sip_username' => (string) ($device['sip_username'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param list<array{id: string, type: string, label: string, registered: bool, sip_username: string}> $devices
     */
    private function normalizeOwnedRingOrder(mixed $value, array $devices): string
    {
        $known = [];
        foreach ($devices as $device) {
            $known[] = $device['id'];
        }
        $picked = [];
        foreach ($this->ringOrderIds($value) as $id) {
            if (in_array($id, $known, true) && !in_array($id, $picked, true)) {
                $picked[] = $id;
            }
        }
        foreach ($known as $id) {
            if (!in_array($id, $picked, true)) {
                $picked[] = $id;
            }
        }

        return implode(',', $picked);
    }

    /**
     * @return list<string>
     */
    private function ringOrderIds(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            $raw = $value;
        } else {
            $raw = preg_split('/[\s,;]+/', trim((string) $value)) ?: [];
        }
        $out = [];
        foreach ($raw as $item) {
            $id = trim((string) $item);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     */
    private function optionalString(array $payload, array $existing, string $key): string
    {
        if (array_key_exists($key, $payload)) {
            return trim((string) $payload[$key]);
        }

        return trim((string) ($existing[$key] ?? ''));
    }

    private function boolVal(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        $raw = strtolower(trim((string) $value));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }
}
