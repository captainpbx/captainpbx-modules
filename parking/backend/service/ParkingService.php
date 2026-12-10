<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Service;

use CaptainPbx\CaptainCore\Telephony\ReservedDialNumbers;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Telephony\ExtensionSelfService;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\TenantParkingLot;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class ParkingService implements TenantParkingLot
{
    private const FIND_SLOTS = ['first', 'next'];
    private const SPACE_MIN = 40000;
    private const SPACE_MAX = 89999;
    private const SLOT_CAP = 50;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly DestinationRegistry $destinations,
        private readonly MohClassLookup $moh,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
        private readonly ExtensionSelfService $features,
        private readonly ParkedAmiCache $amiCache,
        private readonly ParkingSettingsStore $liveSettings,
        private readonly ?ReservedDialNumbers $reservedNumbers = null,
    ) {
    }

    public function defaultLotName(string $tenantSlug): ?string
    {
        foreach ($this->tenants->activeTenants() as $tenant) {
            if ((string) $tenant['slug'] !== $tenantSlug) {
                continue;
            }
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('parking_lots', $ctx)->filter([['is_default', '=', 1], ['enabled', '=', 1]]) as $row) {
                return EndpointName::parkingLot($tenantSlug, (string) $row['id']);
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('parking.read');

        return $this->listIn($this->current->requireTenant());
    }

    /**
     * Live occupancy for this tenant. Portal and admin share the same read model.
     *
     * @return array{calls: list<array<string, mixed>>, slots: list<array<string, mixed>>, my_number: string, lot_extension: string, poll_ms: int}
     */
    public function occupied(): array
    {
        $this->authOccupancy();
        $ctx = $this->current->requireTenant();
        $lots = $this->listIn($ctx);
        $spaceMap = [];
        foreach ($lots as $lot) {
            if (empty($lot['enabled'])) {
                continue;
            }
            $asteriskLot = (string) ($lot['asterisk_lot'] ?? '');
            foreach ($lot['spaces'] ?? [] as $space) {
                if (!is_array($space)) {
                    continue;
                }
                $spaceMap[(int) ($space['asterisk_space'] ?? 0)] = [
                    'slot' => (string) ($space['tenant_slot'] ?? ''),
                    'lot_id' => (string) ($lot['id'] ?? ''),
                    'lot_name' => (string) ($lot['name'] ?? ''),
                    'lot_extension' => (string) ($lot['lot_extension'] ?? ''),
                    'asterisk_lot' => $asteriskLot,
                ];
            }
        }

        $myNumber = $this->myExtensionNumber();
        $occupiedBySlot = [];
        foreach ($this->amiCache->parkedCalls() as $row) {
            $space = (int) ($row['space'] ?? 0);
            $meta = $spaceMap[$space] ?? null;
            if ($meta === null || $meta['slot'] === '') {
                continue;
            }
            $amiLot = (string) ($row['lot'] ?? '');
            if ($amiLot !== '' && $meta['asterisk_lot'] !== '' && $amiLot !== $meta['asterisk_lot']) {
                continue;
            }
            $parker = $this->extensionDigits((string) ($row['parker_number'] ?? ''));
            $callerNumber = $this->extensionDigits((string) ($row['caller_number'] ?? ''));
            $callerName = trim((string) ($row['caller_name'] ?? ''));
            $occupiedBySlot[$meta['slot']] = [
                'slot' => $meta['slot'],
                'lot_id' => $meta['lot_id'],
                'lot_name' => $meta['lot_name'],
                'lot_extension' => $meta['lot_extension'],
                'caller_number' => $callerNumber,
                'caller_name' => $callerName,
                'parker_number' => $parker,
                'mine' => $myNumber !== '' && $parker === $myNumber,
                'duration' => max(0, (int) ($row['duration'] ?? 0)),
                'timeout' => max(0, (int) ($row['timeout'] ?? 0)),
            ];
        }

        $slots = [];
        foreach ($lots as $lot) {
            if (empty($lot['enabled'])) {
                continue;
            }
            foreach ($lot['spaces'] ?? [] as $space) {
                if (!is_array($space)) {
                    continue;
                }
                $slot = (string) ($space['tenant_slot'] ?? '');
                if ($slot === '') {
                    continue;
                }
                $occ = $occupiedBySlot[$slot] ?? null;
                $slots[] = [
                    'slot' => $slot,
                    'lot_id' => (string) ($lot['id'] ?? ''),
                    'lot_name' => (string) ($lot['name'] ?? ''),
                    'lot_extension' => (string) ($lot['lot_extension'] ?? ''),
                    'occupied' => $occ !== null,
                    'caller_number' => $occ['caller_number'] ?? '',
                    'caller_name' => $occ['caller_name'] ?? '',
                    'parker_number' => $occ['parker_number'] ?? '',
                    'mine' => (bool) ($occ['mine'] ?? false),
                    'duration' => (int) ($occ['duration'] ?? 0),
                    'timeout' => (int) ($occ['timeout'] ?? 0),
                ];
            }
        }

        $calls = array_values($occupiedBySlot);
        usort($calls, static function (array $a, array $b): int {
            if ((bool) $a['mine'] !== (bool) $b['mine']) {
                return (bool) $a['mine'] ? -1 : 1;
            }

            return ((int) $a['slot']) <=> ((int) $b['slot']);
        });

        return [
            'calls' => $calls,
            'slots' => $slots,
            'my_number' => $myNumber,
            'lot_extension' => $this->defaultLotExtension($lots),
            'poll_ms' => (int) $this->liveSettings->get()['occupied_poll_ms'],
        ];
    }

    /** @return list<array{id: string, name: string, asterisk_class: string}> */
    public function mohOptions(): array
    {
        $this->auth('parking.read');

        return $this->moh->listClasses($this->current->requireTenant());
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('parking.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('parking.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalize($payload, [], $ctx);
        $fields['asterisk_space_start'] = $this->allocateRange((int) $fields['slot_count'], null, null);
        $id = $this->factory->tenant('parking_lots', $ctx)->insert($fields);
        if (!empty($fields['is_default'])) {
            $this->clearOtherDefaults($ctx, $id);
        }
        $this->replaceSpaces($ctx, $id, (int) $fields['slot_start'], (int) $fields['slot_count'], (int) $fields['asterisk_space_start']);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /**
     * Create the Default lot (70 / 71–78) when this tenant has none.
     * Apply and CLI both call this so any SIP phone can park without an admin visit.
     */
    public function ensureDefault(TenantContext $ctx): bool
    {
        if (!$this->tenants->exists((string) $ctx->tenantId())) {
            return false;
        }
        foreach ($this->factory->tenant('parking_lots', $ctx)->filter([]) as $_) {
            return false;
        }
        $fields = $this->normalize([
            'name' => 'Default',
            'lot_extension' => '70',
            'slot_start' => 71,
            'slot_count' => 8,
            'parking_time' => 90,
            'comeback_dial_time' => 20,
            'find_slot' => 'first',
            'is_default' => true,
            'destination_type' => 'hangup',
        ], [], $ctx);
        $fields['asterisk_space_start'] = $this->allocateRange((int) $fields['slot_count'], null, null);
        $id = $this->factory->tenant('parking_lots', $ctx)->insert($fields);
        $this->replaceSpaces($ctx, $id, (int) $fields['slot_start'], (int) $fields['slot_count'], (int) $fields['asterisk_space_start']);
        $this->apply->markPending();

        return true;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('parking.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        $fields = $this->normalize($payload, $old, $ctx);
        $count = (int) $fields['slot_count'];
        $preferred = (int) ($old['asterisk_space_start'] ?? 0);
        $fields['asterisk_space_start'] = $this->allocateRange($count, $preferred > 0 ? $preferred : null, $id);
        $this->factory->tenant('parking_lots', $ctx)->update($id, $fields);
        if (!empty($fields['is_default'])) {
            $this->clearOtherDefaults($ctx, $id);
        }
        $this->replaceSpaces($ctx, $id, (int) $fields['slot_start'], $count, (int) $fields['asterisk_space_start']);
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('parking.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        foreach ($this->factory->tenant('parking_lot_spaces', $ctx)->where(['lot_id' => $id]) as $row) {
            $this->factory->tenant('parking_lot_spaces', $ctx)->delete((string) $row['id']);
        }
        $this->factory->tenant('parking_lots', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /**
     * @return list<array{
     *   tenant_slug: string,
     *   context: TenantContext,
     *   rows: list<array<string, mixed>>
     * }>
     */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            try {
                $this->ensureDefault($ctx);
            } catch (ValidationException) {
                // Lot 70 / 71 already used - admin must add a lot.
            }
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'rows' => $this->listIn($ctx),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        return array_map(
            fn (array $r): array => $this->hydrate($r, $ctx),
            $this->factory->tenant('parking_lots', $ctx)->filter([], 'lot_extension'),
        );
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('parking_lots', $ctx)->find($id)
            ?? throw new NotFoundException('Parking lot not found');
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function normalize(array $payload, array $old, TenantContext $ctx): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $lotExt = trim((string) ($payload['lot_extension'] ?? $old['lot_extension'] ?? '70'));
        if ($name === '' || $lotExt === '') {
            throw new ValidationException(['parking' => ['name_and_lot_extension_required']]);
        }
        if (!preg_match('/^[0-9]{2,8}$/', $lotExt)) {
            throw new ValidationException(['lot_extension' => ['digits_2_to_8']]);
        }
        $slotStart = (int) ($payload['slot_start'] ?? $old['slot_start'] ?? ((int) $lotExt + 1));
        if ($slotStart < 1 || $slotStart > 99999999) {
            throw new ValidationException(['slot_start' => ['invalid']]);
        }
        $slotCount = (int) ($payload['slot_count'] ?? $old['slot_count'] ?? 8);
        $slotCount = max(1, min(self::SLOT_CAP, $slotCount));
        $parkingTime = max(15, min(3600, (int) ($payload['parking_time'] ?? $old['parking_time'] ?? 90)));
        $comeback = max(5, min(300, (int) ($payload['comeback_dial_time'] ?? $old['comeback_dial_time'] ?? 20)));
        $find = strtolower(trim((string) ($payload['find_slot'] ?? $old['find_slot'] ?? 'first')));
        if (!in_array($find, self::FIND_SLOTS, true)) {
            throw new ValidationException(['find_slot' => ['invalid']]);
        }
        $mohId = $payload['moh_class_id'] ?? $old['moh_class_id'] ?? null;
        $mohId = is_string($mohId) && $mohId !== '' ? $mohId : null;
        if ($mohId !== null && $this->moh->asteriskClassName($ctx, $mohId) === null) {
            throw new ValidationException(['moh_class_id' => ['unknown']]);
        }
        $cid = trim((string) ($payload['cid_prefix'] ?? $old['cid_prefix'] ?? ''));
        $cid = $cid === '' ? null : mb_substr($cid, 0, 64);
        $alert = trim((string) ($payload['alert_info'] ?? $old['alert_info'] ?? ''));
        $alert = $alert === '' ? null : mb_substr($alert, 0, 128);

        $type = trim((string) ($payload['destination_type'] ?? $old['destination_type'] ?? 'hangup'));
        $destId = $payload['destination_id'] ?? $old['destination_id'] ?? null;
        $arg = $payload['destination_arg'] ?? $old['destination_arg'] ?? null;
        if ($type === '') {
            throw new ValidationException(['destination' => ['required']]);
        }
        $ref = new DestinationRef(
            $type,
            is_string($destId) && $destId !== '' ? $destId : null,
            is_string($arg) && $arg !== '' ? $arg : null,
        );
        if (!$this->destinations->exists($ctx, $ref)) {
            throw new ValidationException(['destination' => ['unknown_or_cross_tenant']]);
        }
        if ($ref->type === 'parking' && $ref->id !== null && $ref->id === ($old['id'] ?? null)) {
            throw new ValidationException(['destination' => ['self_reference']]);
        }

        $except = isset($old['id']) ? (string) $old['id'] : null;
        $this->assertNumbersAvailable($ctx, $lotExt, $slotStart, $slotCount, $except);

        $hasDefault = false;
        foreach ($this->factory->tenant('parking_lots', $ctx)->where(['is_default' => 1]) as $row) {
            if ($except !== null && (string) $row['id'] === $except) {
                continue;
            }
            $hasDefault = true;
            break;
        }
        $isDefault = array_key_exists('is_default', $payload)
            ? !empty($payload['is_default'])
            : (!empty($old['is_default']) || !$hasDefault);

        return [
            'name' => $name,
            'lot_extension' => $lotExt,
            'slot_start' => $slotStart,
            'slot_count' => $slotCount,
            'parking_time' => $parkingTime,
            'comeback_dial_time' => $comeback,
            'moh_class_id' => $mohId,
            'find_slot' => $find,
            'hints' => array_key_exists('hints', $payload)
                ? (!empty($payload['hints']) ? 1 : 0)
                : (!empty($old['hints'] ?? true) ? 1 : 0),
            'announce_slot' => array_key_exists('announce_slot', $payload)
                ? (!empty($payload['announce_slot']) ? 1 : 0)
                : (!empty($old['announce_slot'] ?? true) ? 1 : 0),
            'comeback_to_parker' => array_key_exists('comeback_to_parker', $payload)
                ? (!empty($payload['comeback_to_parker']) ? 1 : 0)
                : (!empty($old['comeback_to_parker'] ?? true) ? 1 : 0),
            'destination_type' => $ref->type,
            'destination_id' => $ref->id,
            'destination_arg' => $ref->arg,
            'cid_prefix' => $cid,
            'alert_info' => $alert,
            'is_default' => $isDefault ? 1 : 0,
            'visibility' => 'tenant',
            'enabled' => array_key_exists('enabled', $payload)
                ? (!empty($payload['enabled']) ? 1 : 0)
                : (!empty($old['enabled'] ?? true) ? 1 : 0),
        ];
    }

    private function assertNumbersAvailable(TenantContext $ctx, string $lotExt, int $slotStart, int $slotCount, ?string $exceptLotId): void
    {
        $this->reservedNumbers?->assertFree($ctx, $lotExt, 'lot_extension');
        $claimed = [];
        $claimed[$lotExt] = 'lot';
        for ($i = 0; $i < $slotCount; ++$i) {
            $slot = (string) ($slotStart + $i);
            if (isset($claimed[$slot])) {
                throw new ValidationException(['slot_start' => ['overlaps_lot_extension']]);
            }
            $claimed[$slot] = 'slot';
        }
        $tenantId = $ctx->tenantId();
        foreach ($this->extensions->compileHints() as $hint) {
            if ((string) $hint['tenant_id'] === $tenantId && isset($claimed[(string) $hint['number']])) {
                throw new ValidationException(['lot_extension' => ['conflicts_with_extension']]);
            }
        }
        $this->assertTableNumbers($ctx, 'ringgroups', 'extension', $claimed, 'conflicts_with_ringgroup');
        $this->assertTableNumbers($ctx, 'page_groups', 'extension', $claimed, 'conflicts_with_page');
        foreach ($this->factory->tenant('parking_lots', $ctx)->filter([]) as $row) {
            if ($exceptLotId !== null && (string) $row['id'] === $exceptLotId) {
                continue;
            }
            $otherExt = (string) $row['lot_extension'];
            if (isset($claimed[$otherExt])) {
                throw new ValidationException(['lot_extension' => ['unique']]);
            }
            $start = (int) $row['slot_start'];
            $count = (int) $row['slot_count'];
            for ($i = 0; $i < $count; ++$i) {
                $slot = (string) ($start + $i);
                if (isset($claimed[$slot])) {
                    throw new ValidationException(['slot_start' => ['overlaps_other_lot']]);
                }
            }
            if (isset($claimed[(string) $row['name']])) {
                // name uniqueness is a DB unique; skip
            }
        }
    }

    /**
     * @param array<string, string> $claimed
     */
    private function assertTableNumbers(TenantContext $ctx, string $table, string $column, array $claimed, string $error): void
    {
        try {
            foreach ($this->factory->tenant($table, $ctx)->filter([]) as $row) {
                $num = (string) ($row[$column] ?? '');
                if ($num !== '' && isset($claimed[$num])) {
                    throw new ValidationException(['lot_extension' => [$error]]);
                }
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            // Module table not installed.
        }
    }

    private function allocateRange(int $count, ?int $preferredStart, ?string $exceptLotId): int
    {
        $used = $this->occupiedGlobalSpaces($exceptLotId);
        if ($preferredStart !== null && $this->rangeFree($preferredStart, $count, $used)) {
            return $preferredStart;
        }
        for ($cursor = self::SPACE_MIN; $cursor + $count - 1 <= self::SPACE_MAX; ++$cursor) {
            if ($this->rangeFree($cursor, $count, $used)) {
                return $cursor;
            }
        }
        throw new ValidationException(['slot_count' => ['asterisk_spaces_exhausted']]);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function occupiedGlobalSpaces(?string $exceptLotId): array
    {
        $used = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            foreach ($this->factory->tenant('parking_lots', $ctx)->filter([]) as $row) {
                if ($exceptLotId !== null && (string) $row['id'] === $exceptLotId) {
                    continue;
                }
                $start = (int) ($row['asterisk_space_start'] ?? 0);
                $count = (int) ($row['slot_count'] ?? 0);
                if ($start > 0 && $count > 0) {
                    $used[] = [$start, $start + $count - 1];
                }
            }
        }

        return $used;
    }

    /**
     * @param list<array{0: int, 1: int}> $used
     */
    private function rangeFree(int $start, int $count, array $used): bool
    {
        $end = $start + $count - 1;
        foreach ($used as [$a, $b]) {
            if ($start <= $b && $end >= $a) {
                return false;
            }
        }

        return true;
    }

    private function replaceSpaces(TenantContext $ctx, string $lotId, int $slotStart, int $slotCount, int $spaceStart): void
    {
        foreach ($this->factory->tenant('parking_lot_spaces', $ctx)->where(['lot_id' => $lotId]) as $row) {
            $this->factory->tenant('parking_lot_spaces', $ctx)->delete((string) $row['id']);
        }
        for ($i = 0; $i < $slotCount; ++$i) {
            $this->factory->tenant('parking_lot_spaces', $ctx)->insert([
                'lot_id' => $lotId,
                'tenant_slot' => (string) ($slotStart + $i),
                'asterisk_space' => $spaceStart + $i,
            ]);
        }
    }

    private function clearOtherDefaults(TenantContext $ctx, string $keepId): void
    {
        foreach ($this->factory->tenant('parking_lots', $ctx)->where(['is_default' => 1]) as $row) {
            if ((string) $row['id'] === $keepId) {
                continue;
            }
            $this->factory->tenant('parking_lots', $ctx)->update((string) $row['id'], ['is_default' => 0]);
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['hints'] = !empty($row['hints']);
        $row['announce_slot'] = !empty($row['announce_slot']);
        $row['comeback_to_parker'] = !empty($row['comeback_to_parker']);
        $row['is_default'] = !empty($row['is_default']);
        $row['enabled'] = !empty($row['enabled']);
        $row['slot_start'] = (int) ($row['slot_start'] ?? 0);
        $row['slot_count'] = (int) ($row['slot_count'] ?? 0);
        $row['parking_time'] = (int) ($row['parking_time'] ?? 90);
        $row['comeback_dial_time'] = (int) ($row['comeback_dial_time'] ?? 20);
        $row['asterisk_space_start'] = (int) ($row['asterisk_space_start'] ?? 0);
        $row['slot_end'] = $row['slot_start'] + $row['slot_count'] - 1;
        $row['moh_class_id'] = isset($row['moh_class_id']) && is_string($row['moh_class_id']) && $row['moh_class_id'] !== ''
            ? $row['moh_class_id']
            : null;
        $spaces = [];
        foreach ($this->factory->tenant('parking_lot_spaces', $ctx)->filter(
            [['lot_id', '=', (string) $row['id']]],
            'asterisk_space',
            'ASC',
        ) as $s) {
            $spaces[] = [
                'tenant_slot' => (string) $s['tenant_slot'],
                'asterisk_space' => (int) $s['asterisk_space'],
            ];
        }
        $row['spaces'] = $spaces;
        $ref = new DestinationRef(
            (string) ($row['destination_type'] ?? 'hangup'),
            isset($row['destination_id']) && is_string($row['destination_id']) ? $row['destination_id'] : null,
            isset($row['destination_arg']) && is_string($row['destination_arg']) ? $row['destination_arg'] : null,
        );
        $row['destination_label'] = $this->destinations->labelFor($ctx, $ref);
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $row['asterisk_lot'] = $slug !== '' ? EndpointName::parkingLot($slug, (string) $row['id']) : null;

        return $row;
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }

    private function authOccupancy(): void
    {
        $identity = $this->session->requireIdentity();
        if ($this->authorizer->can($identity, 'portal.read') || $this->authorizer->can($identity, 'parking.read')) {
            return;
        }
        $this->authorizer->authorize($identity, 'portal.read');
    }

    /**
     * @param list<array<string, mixed>> $lots
     */
    private function defaultLotExtension(array $lots): string
    {
        foreach ($lots as $lot) {
            if (!empty($lot['enabled']) && !empty($lot['is_default'])) {
                $ext = trim((string) ($lot['lot_extension'] ?? ''));
                if ($ext !== '') {
                    return $ext;
                }
            }
        }
        foreach ($lots as $lot) {
            if (!empty($lot['enabled'])) {
                $ext = trim((string) ($lot['lot_extension'] ?? ''));
                if ($ext !== '') {
                    return $ext;
                }
            }
        }

        return '';
    }

    private function myExtensionNumber(): string
    {
        try {
            $snap = $this->features->snapshot($this->session->requireIdentity()->id);
        } catch (\Throwable) {
            return '';
        }
        if (!is_array($snap)) {
            return '';
        }

        return trim((string) ($snap['number'] ?? ''));
    }

    private function extensionDigits(string $raw): string
    {
        $trim = trim($raw);
        if ($trim === '') {
            return '';
        }
        if (preg_match('/^(\d{2,15})$/', $trim, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/(?:^|[^\d])(\d{2,8})(?:@|_at_|$|[^\d])/', $trim, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/(\d{2,15})/', $trim, $m) === 1) {
            return $m[1];
        }

        return $trim;
    }
}
