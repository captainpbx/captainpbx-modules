<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class BusinessHoursService
{
    private const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
    private const OVERRIDES = ['auto', 'force_open', 'force_closed'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly DestinationRegistry $destinations,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TransactionManager $tx,
        private readonly ApplyState $apply,
        private readonly AmiClient $ami,
    ) {
    }

    /** @return array{timezone: string, os_timezone: ?string, now_local: string, now_iso: string, weekday: string} */
    public function clock(?string $timezone = null): array
    {
        $this->auth('businesshours.read');
        $system = $this->systemTimezone();
        $zoneName = $timezone !== null && $timezone !== '' ? $timezone : $system;
        try {
            $tz = new DateTimeZone($zoneName);
        } catch (Exception) {
            $tz = new DateTimeZone($system);
            $zoneName = $system;
        }
        $now = new DateTimeImmutable('now', $tz);
        $os = null;
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        if (is_string($row['os_timezone'] ?? null) && $row['os_timezone'] !== '') {
            $os = (string) $row['os_timezone'];
        }

        return [
            'timezone' => $zoneName,
            'system_timezone' => $system,
            'os_timezone' => $os,
            'now_local' => $now->format('Y-m-d H:i:s'),
            'now_iso' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'weekday' => strtolower($now->format('D')),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listSchedules(): array
    {
        $this->auth('businesshours.read');
        return $this->listSchedulesIn($this->current->requireTenant());
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createSchedule(array $payload): array
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        [$fields, $intervals] = $this->normalizeSchedule($payload, []);
        $id = $this->tx->run(function () use ($ctx, $fields, $intervals): string {
            $id = $this->factory->tenant('businesshours_schedules', $ctx)->insert($fields);
            $this->replaceIntervals($ctx, $id, $intervals);
            return $id;
        });
        $this->apply->markPending();
        return $this->hydrateSchedule($this->requireSchedule($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateSchedule(string $id, array $payload): array
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrateSchedule($this->requireSchedule($ctx, $id), $ctx);
        [$fields, $intervals] = $this->normalizeSchedule($payload, $old);
        $this->tx->run(function () use ($ctx, $id, $fields, $intervals): void {
            $this->factory->tenant('businesshours_schedules', $ctx)->update($id, $fields);
            $this->replaceIntervals($ctx, $id, $intervals);
        });
        $this->apply->markPending();
        return $this->hydrateSchedule($this->requireSchedule($ctx, $id), $ctx);
    }

    public function deleteSchedule(string $id): void
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $this->requireSchedule($ctx, $id);
        foreach ($this->factory->tenant('businesshours_profiles', $ctx)->where(['schedule_id' => $id]) as $_) {
            throw new ValidationException(['schedule' => ['in_use_by_profile']]);
        }
        $this->tx->run(function () use ($ctx, $id): void {
            $this->deleteWhere($this->factory->tenant('businesshours_schedule_intervals', $ctx), 'schedule_id', $id);
            $this->factory->tenant('businesshours_schedules', $ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @return list<array<string, mixed>> */
    public function listProfiles(): array
    {
        $this->auth('businesshours.read');
        return $this->listProfilesIn($this->current->requireTenant());
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createProfile(array $payload): array
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $fields = $this->normalizeProfile($payload, [], null);
        $id = $this->factory->tenant('businesshours_profiles', $ctx)->insert($fields);
        $this->apply->markPending();
        return $this->hydrateProfile($this->requireProfile($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateProfile(string $id, array $payload): array
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrateProfile($this->requireProfile($ctx, $id), $ctx);
        $fields = $this->normalizeProfile($payload, $old, $id);
        $this->factory->tenant('businesshours_profiles', $ctx)->update($id, $fields);
        $this->apply->markPending();
        return $this->hydrateProfile($this->requireProfile($ctx, $id), $ctx);
    }

    public function deleteProfile(string $id): void
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $this->requireProfile($ctx, $id);
        $this->factory->tenant('businesshours_profiles', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function setOverride(string $id, array $payload): array
    {
        $this->auth('businesshours.write');
        $ctx = $this->current->requireTenant();
        $this->requireProfile($ctx, $id);
        $override = (string) ($payload['override'] ?? 'auto');
        if (!in_array($override, self::OVERRIDES, true)) {
            throw new ValidationException(['override' => ['invalid']]);
        }
        $this->factory->tenant('businesshours_profiles', $ctx)->update($id, ['override' => $override]);
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        if ($slug !== '') {
            $fam = EndpointName::businessHoursFamily();
            $key = EndpointName::businessHoursKey($slug, $id);
            if ($override === 'force_open') {
                $this->ami->databasePut($fam, $key, 'open');
            } elseif ($override === 'force_closed') {
                $this->ami->databasePut($fam, $key, 'closed');
            } else {
                $this->ami->databaseDel($fam, $key);
            }
        }

        return $this->hydrateProfile($this->requireProfile($ctx, $id), $ctx);
    }

    /** @return list<array{tenant_slug: string, context: TenantContext, profiles: list<array<string, mixed>>}> */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = [
                'tenant_slug' => (string) $tenant['slug'],
                'context' => $ctx,
                'profiles' => $this->listProfilesIn($ctx),
            ];
        }

        return $out;
    }

    public function systemTimezone(): string
    {
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        $timezone = is_string($row['timezone'] ?? null) && $row['timezone'] !== ''
            ? (string) $row['timezone']
            : 'UTC';
        try {
            new DateTimeZone($timezone);
        } catch (Exception) {
            return 'UTC';
        }

        return $timezone;
    }

    /** @return list<array<string, mixed>> */
    private function listSchedulesIn(TenantContext $ctx): array
    {
        return array_map(
            fn (array $r): array => $this->hydrateSchedule($r, $ctx),
            $this->factory->tenant('businesshours_schedules', $ctx)->filter([], 'name'),
        );
    }

    /** @return list<array<string, mixed>> */
    private function listProfilesIn(TenantContext $ctx): array
    {
        return array_map(
            fn (array $r): array => $this->hydrateProfile($r, $ctx),
            $this->factory->tenant('businesshours_profiles', $ctx)->filter([], 'name'),
        );
    }

    /** @return array<string, mixed> */
    private function requireSchedule(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('businesshours_schedules', $ctx)->find($id)
            ?? throw new NotFoundException('Business Hours schedule not found');
    }

    /** @return array<string, mixed> */
    private function requireProfile(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('businesshours_profiles', $ctx)->find($id)
            ?? throw new NotFoundException('Business Hours profile not found');
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrateSchedule(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['enabled'] = (bool) $row['enabled'];
        $intervals = $this->factory->tenant('businesshours_schedule_intervals', $ctx)
            ->filter([['schedule_id', '=', $row['id']]], 'sort_order');
        $row['intervals'] = array_map(static fn (array $i): array => [
            'time_start' => (string) ($i['time_start'] ?? ''),
            'time_finish' => (string) ($i['time_finish'] ?? ''),
            'weekday_start' => (string) ($i['weekday_start'] ?? ''),
            'weekday_finish' => (string) ($i['weekday_finish'] ?? ''),
            'mday_start' => (string) ($i['mday_start'] ?? ''),
            'mday_finish' => (string) ($i['mday_finish'] ?? ''),
            'month_start' => (string) ($i['month_start'] ?? ''),
            'month_finish' => (string) ($i['month_finish'] ?? ''),
        ], $intervals);

        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrateProfile(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['enabled'] = (bool) $row['enabled'];
        $row['timezone'] = (string) ($row['timezone'] ?? '');
        $row['code'] = trim((string) ($row['code'] ?? ''));
        $row['override'] = (string) ($row['override'] ?? 'auto');
        $open = new DestinationRef(
            (string) $row['open_destination_type'],
            $row['open_destination_id'] ? (string) $row['open_destination_id'] : null,
            $row['open_destination_arg'] ? (string) $row['open_destination_arg'] : null,
        );
        $closed = new DestinationRef(
            (string) $row['closed_destination_type'],
            $row['closed_destination_id'] ? (string) $row['closed_destination_id'] : null,
            $row['closed_destination_arg'] ? (string) $row['closed_destination_arg'] : null,
        );
        $row['open_destination_label'] = $this->destinations->exists($ctx, $open)
            ? $this->destinations->labelFor($ctx, $open)
            : 'Missing destination';
        $row['closed_destination_label'] = $this->destinations->exists($ctx, $closed)
            ? $this->destinations->labelFor($ctx, $closed)
            : 'Missing destination';
        $schedule = $this->factory->tenant('businesshours_schedules', $ctx)->find((string) $row['schedule_id']);
        $row['schedule_name'] = $schedule ? (string) $schedule['name'] : 'Missing schedule';
        $row['schedule_enabled'] = $schedule ? (bool) $schedule['enabled'] : false;
        $row['intervals'] = $schedule && !empty($schedule['enabled'])
            ? $this->hydrateSchedule($schedule, $ctx)['intervals']
            : [];

        return $row;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function normalizeSchedule(array $payload, array $old): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $intervals = $payload['intervals'] ?? $old['intervals'] ?? [];
        if (!is_array($intervals) || $intervals === []) {
            throw new ValidationException(['intervals' => ['at_least_one_required']]);
        }
        $clean = [];
        foreach ($intervals as $interval) {
            if (!is_array($interval)) {
                continue;
            }
            $clean[] = $this->normalizeInterval($interval);
        }
        if ($clean === []) {
            throw new ValidationException(['intervals' => ['at_least_one_required']]);
        }

        return [[
            'name' => $name,
            'notes' => trim((string) ($payload['notes'] ?? $old['notes'] ?? '')),
            'enabled' => array_key_exists('enabled', $payload)
                ? (!empty($payload['enabled']) ? 1 : 0)
                : (!empty($old['enabled'] ?? true) ? 1 : 0),
        ], $clean];
    }

    /** @param array<string, mixed> $interval @return array<string, mixed> */
    private function normalizeInterval(array $interval): array
    {
        $timeStart = $this->normalizeTime((string) ($interval['time_start'] ?? ''));
        $timeFinish = $this->normalizeTime((string) ($interval['time_finish'] ?? ''));
        if (($timeStart === '') !== ($timeFinish === '')) {
            throw new ValidationException(['intervals' => ['time_range_incomplete']]);
        }
        $weekdayStart = $this->normalizeWeekday((string) ($interval['weekday_start'] ?? ''));
        $weekdayFinish = $this->normalizeWeekday((string) ($interval['weekday_finish'] ?? ''));
        if (($weekdayStart === '') !== ($weekdayFinish === '')) {
            throw new ValidationException(['intervals' => ['weekday_range_incomplete']]);
        }
        $mdayStart = $this->normalizeMday((string) ($interval['mday_start'] ?? ''));
        $mdayFinish = $this->normalizeMday((string) ($interval['mday_finish'] ?? ''));
        if (($mdayStart === '') !== ($mdayFinish === '')) {
            throw new ValidationException(['intervals' => ['mday_range_incomplete']]);
        }
        $monthStart = $this->normalizeMonth((string) ($interval['month_start'] ?? ''));
        $monthFinish = $this->normalizeMonth((string) ($interval['month_finish'] ?? ''));
        if (($monthStart === '') !== ($monthFinish === '')) {
            throw new ValidationException(['intervals' => ['month_range_incomplete']]);
        }

        return [
            'time_start' => $timeStart,
            'time_finish' => $timeFinish,
            'weekday_start' => $weekdayStart,
            'weekday_finish' => $weekdayFinish,
            'mday_start' => $mdayStart,
            'mday_finish' => $mdayFinish,
            'month_start' => $monthStart,
            'month_finish' => $monthFinish,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function normalizeProfile(array $payload, array $old, ?string $selfId): array
    {
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $scheduleId = (string) ($payload['schedule_id'] ?? $old['schedule_id'] ?? '');
        if ($name === '' || $scheduleId === '') {
            throw new ValidationException(['profile' => ['name_and_schedule_required']]);
        }
        $this->requireSchedule($ctx, $scheduleId);
        $timezone = trim((string) ($payload['timezone'] ?? $old['timezone'] ?? ''));
        if ($timezone !== '') {
            try {
                new DateTimeZone($timezone);
            } catch (Exception) {
                throw new ValidationException(['timezone' => ['invalid_iana']]);
            }
        }
        $override = (string) ($payload['override'] ?? $old['override'] ?? 'auto');
        if (!in_array($override, self::OVERRIDES, true)) {
            $override = 'auto';
        }
        $open = $this->normalizeDest($payload, $old, 'open');
        $closed = $this->normalizeDest($payload, $old, 'closed');
        if (!$this->destinations->exists($ctx, $open) || !$this->destinations->exists($ctx, $closed)) {
            throw new ValidationException(['destination' => ['unknown_or_cross_tenant']]);
        }
        $this->assertNoCycle($ctx, $selfId, $open, $closed);
        $code = $this->normalizeCode($ctx, (string) ($payload['code'] ?? $old['code'] ?? ''), $selfId);

        return [
            'name' => $name,
            'schedule_id' => $scheduleId,
            'timezone' => $timezone,
            'code' => $code,
            'open_destination_type' => $open->type,
            'open_destination_id' => $open->id,
            'open_destination_arg' => $open->arg,
            'closed_destination_type' => $closed->type,
            'closed_destination_id' => $closed->id,
            'closed_destination_arg' => $closed->arg,
            'override' => $override,
            'enabled' => array_key_exists('enabled', $payload)
                ? (!empty($payload['enabled']) ? 1 : 0)
                : (!empty($old['enabled'] ?? true) ? 1 : 0),
        ];
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $old */
    private function normalizeDest(array $payload, array $old, string $side): DestinationRef
    {
        $type = trim((string) ($payload[$side . '_destination_type'] ?? $old[$side . '_destination_type'] ?? ''));
        $id = $payload[$side . '_destination_id'] ?? $old[$side . '_destination_id'] ?? null;
        $arg = $payload[$side . '_destination_arg'] ?? $old[$side . '_destination_arg'] ?? null;
        if ($type === '') {
            throw new ValidationException([$side . '_destination' => ['required']]);
        }

        return new DestinationRef(
            $type,
            is_string($id) && $id !== '' ? $id : null,
            is_string($arg) && $arg !== '' ? $arg : null,
        );
    }

    private function normalizeCode(TenantContext $ctx, string $raw, ?string $selfId): string
    {
        $code = trim($raw);
        if ($code === '') {
            $code = $this->nextCode($ctx, $selfId);
        }
        $code = ltrim($code, '0');
        if (preg_match('/^[1-9][0-9]{0,3}$/', $code) !== 1) {
            throw new ValidationException(['code' => ['digits_1_to_4']]);
        }
        foreach ($this->factory->tenant('businesshours_profiles', $ctx)->where(['code' => $code]) as $row) {
            if ($selfId === null || (string) $row['id'] !== $selfId) {
                throw new ValidationException(['code' => ['unique']]);
            }
        }

        return $code;
    }

    private function nextCode(TenantContext $ctx, ?string $selfId): string
    {
        $used = [];
        foreach ($this->factory->tenant('businesshours_profiles', $ctx)->filter([], 'name') as $row) {
            if ($selfId !== null && (string) $row['id'] === $selfId) {
                continue;
            }
            $code = trim((string) ($row['code'] ?? ''));
            if ($code !== '' && preg_match('/^[0-9]{1,4}$/', $code) === 1) {
                $used[(int) $code] = true;
            }
        }
        for ($n = 1; $n <= 9999; ++$n) {
            if (!isset($used[$n])) {
                return (string) $n;
            }
        }

        throw new ValidationException(['code' => ['exhausted']]);
    }

    private function assertNoCycle(TenantContext $ctx, ?string $selfId, DestinationRef $open, DestinationRef $closed): void
    {
        foreach ([$open, $closed] as $ref) {
            if ($ref->type !== 'businesshours' || $ref->id === null) {
                continue;
            }
            if ($selfId !== null && $ref->id === $selfId) {
                throw new ValidationException(['destination' => ['self_reference']]);
            }
            $seen = $selfId !== null ? [$selfId => true] : [];
            $queue = [$ref->id];
            $depth = 0;
            while ($queue !== [] && $depth < 12) {
                $id = array_shift($queue);
                if (isset($seen[$id])) {
                    throw new ValidationException(['destination' => ['cycle']]);
                }
                $seen[$id] = true;
                $row = $this->factory->tenant('businesshours_profiles', $ctx)->find($id);
                if ($row === null) {
                    continue;
                }
                foreach (['open_destination', 'closed_destination'] as $side) {
                    if ((string) $row[$side . '_type'] === 'businesshours' && !empty($row[$side . '_id'])) {
                        $queue[] = (string) $row[$side . '_id'];
                    }
                }
                $depth++;
            }
        }
    }

    /** @param list<array<string, mixed>> $intervals */
    private function replaceIntervals(TenantContext $ctx, string $scheduleId, array $intervals): void
    {
        $records = $this->factory->tenant('businesshours_schedule_intervals', $ctx);
        $this->deleteWhere($records, 'schedule_id', $scheduleId);
        foreach ($intervals as $i => $row) {
            $records->insert([
                'schedule_id' => $scheduleId,
                'time_start' => $row['time_start'],
                'time_finish' => $row['time_finish'],
                'weekday_start' => $row['weekday_start'],
                'weekday_finish' => $row['weekday_finish'],
                'mday_start' => $row['mday_start'],
                'mday_finish' => $row['mday_finish'],
                'month_start' => $row['month_start'],
                'month_finish' => $row['month_finish'],
                'sort_order' => $i,
            ]);
        }
    }

    private function normalizeTime(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '*') {
            return '';
        }
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $m) !== 1) {
            throw new ValidationException(['intervals' => ['invalid_time']]);
        }

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    private function normalizeWeekday(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === '*') {
            return '';
        }
        if (!in_array($value, self::WEEKDAYS, true)) {
            throw new ValidationException(['intervals' => ['invalid_weekday']]);
        }

        return $value;
    }

    private function normalizeMday(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '*') {
            return '';
        }
        $n = (int) $value;
        if ($n < 1 || $n > 31 || preg_match('/^(0?[1-9]|[12]\d|3[01])$/', $value) !== 1) {
            throw new ValidationException(['intervals' => ['invalid_mday']]);
        }

        return (string) $n;
    }

    private function normalizeMonth(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === '*') {
            return '';
        }
        if (!in_array($value, self::MONTHS, true)) {
            throw new ValidationException(['intervals' => ['invalid_month']]);
        }

        return $value;
    }

    private function deleteWhere(object $records, string $key, string $value): void
    {
        foreach ($records->where([$key => $value]) as $row) {
            $records->delete((string) $row['id']);
        }
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
