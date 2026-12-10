<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Engine\CallingGuard;

/** One settings row per tenant, created with safe defaults on first read of an organization that still exists. */
final class CaptainRemindSettingsService
{
    private const TABLE = 'captainremind_settings';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx): array
    {
        $rows = $this->factory->tenant(self::TABLE, $ctx);
        $row = $rows->all()[0] ?? null;
        if ($row === null) {
            if (!$this->tenants->exists($ctx->tenantId())) {
                return $this->publicRow($this->defaults($ctx));
            }
            $id = $rows->insert($this->defaults($ctx));
            $row = $rows->find($id) ?? [];
        }

        return $this->publicRow($row);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(TenantContext $ctx, array $payload): array
    {
        if (!$this->tenants->exists($ctx->tenantId())) {
            return $this->get($ctx);
        }
        $current = $this->get($ctx);
        $errors = [];
        $patch = [];
        $str = static fn (string $k, int $max) => array_key_exists($k, $payload) ? substr(trim((string) $payload[$k]), 0, $max) : null;
        foreach (['business_name' => 128, 'callback_number' => 64, 'caller_id' => 64, 'alert_email' => 190, 'default_voice' => 64, 'home_country_code' => 4] as $k => $max) {
            $v = $str($k, $max);
            if ($v !== null) {
                $patch[$k] = $v === '' && $k !== 'business_name' ? null : $v;
            }
        }
        if (array_key_exists('business_name', $patch) && ($patch['business_name'] ?? '') === '') {
            $errors['business_name'][] = 'required';
        }
        if (isset($patch['alert_email']) && $patch['alert_email'] !== null && filter_var($patch['alert_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['alert_email'][] = 'invalid';
        }
        if (array_key_exists('timezone', $payload)) {
            $tz = trim((string) $payload['timezone']);
            if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                $errors['timezone'][] = 'invalid';
            } else {
                $patch['timezone'] = $tz;
            }
        }
        if (array_key_exists('window_days', $payload)) {
            $days = self::days($payload['window_days']);
            if ($days === []) {
                $errors['window_days'][] = 'required';
            }
            $patch['window_days'] = implode(',', $days);
        }
        foreach (['window_start', 'window_end'] as $k) {
            if (array_key_exists($k, $payload)) {
                $v = trim((string) $payload[$k]);
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) !== 1) {
                    $errors[$k][] = 'invalid';
                } else {
                    $patch[$k] = $v;
                }
            }
        }
        foreach (['max_concurrent' => [1, 30], 'calls_per_minute' => [1, 120], 'daily_cap' => [1, 5], 'retention_days' => [7, 730]] as $k => [$min, $max]) {
            if (array_key_exists($k, $payload)) {
                $patch[$k] = max($min, min($max, (int) $payload[$k]));
            }
        }
        foreach (['allow_international', 'require_consent', 'paused'] as $k) {
            if (array_key_exists($k, $payload)) {
                $patch[$k] = !empty($payload[$k]) ? 1 : 0;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($patch !== []) {
            $this->factory->tenant(self::TABLE, $ctx)->update((string) $current['id'], $patch);
        }

        return $this->get($ctx);
    }

    /** @return list<int> */
    public static function days(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($list as $d) {
            $n = (int) $d;
            if ($n >= 1 && $n <= 7 && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        sort($out);

        return $out;
    }

    /** @return array<string, mixed> */
    private function defaults(TenantContext $ctx): array
    {
        $tz = date_default_timezone_get();

        return [
            'business_name' => $this->tenants->name($ctx->tenantId()) ?? 'our office',
            'callback_number' => null,
            'caller_id' => null,
            'timezone' => in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC',
            'window_days' => '1,2,3,4,5,6',
            'window_start' => '09:00',
            'window_end' => '19:00',
            'max_concurrent' => 2,
            'calls_per_minute' => 6,
            'daily_cap' => 1,
            'allow_international' => 0,
            'home_country_code' => null,
            'require_consent' => 0,
            'retention_days' => 90,
            'alert_email' => null,
            'default_voice' => null,
            'paused' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        [$start, $end] = CallingGuard::clampHours((string) ($row['window_start'] ?? '09:00'), (string) ($row['window_end'] ?? '19:00'));

        return [
            'id' => (string) ($row['id'] ?? ''),
            'business_name' => (string) ($row['business_name'] ?? ''),
            'callback_number' => (string) ($row['callback_number'] ?? ''),
            'caller_id' => (string) ($row['caller_id'] ?? ''),
            'timezone' => (string) ($row['timezone'] ?? 'UTC'),
            'window_days' => self::days((string) ($row['window_days'] ?? '1,2,3,4,5')),
            'window_start' => $start,
            'window_end' => $end,
            'max_concurrent' => (int) ($row['max_concurrent'] ?? 2),
            'calls_per_minute' => (int) ($row['calls_per_minute'] ?? 6),
            'daily_cap' => (int) ($row['daily_cap'] ?? 1),
            'allow_international' => !empty($row['allow_international']),
            'home_country_code' => (string) ($row['home_country_code'] ?? ''),
            'require_consent' => !empty($row['require_consent']),
            'retention_days' => (int) ($row['retention_days'] ?? 90),
            'alert_email' => (string) ($row['alert_email'] ?? ''),
            'default_voice' => (string) ($row['default_voice'] ?? ''),
            'paused' => !empty($row['paused']),
            'hard_window' => ['earliest' => CallingGuard::EARLIEST, 'latest' => CallingGuard::LATEST],
        ];
    }
}
