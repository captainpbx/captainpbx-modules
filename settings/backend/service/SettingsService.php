<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Settings\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Retention\RetentionPolicy;
use CaptainPbx\CaptainCore\Database\Retention\TablespaceReclaimer;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use DateTimeZone;
use Exception;

final class SettingsService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TablespaceReclaimer $reclaimer,
    ) {
    }

    public function timezone(): string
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

    public function language(): string
    {
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        $language = is_string($row['language'] ?? null) && $row['language'] !== ''
            ? (string) $row['language']
            : 'en';

        return self::validLanguage($language) ? $language : 'en';
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'settings.read');
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;

        return [
            'product_name' => $row['product_name'] ?? 'CaptainPBX',
            'logo_path' => $row['logo_path'] ?? null,
            'timezone' => $this->timezone(),
            'language' => $this->language(),
            'gtag_enabled' => $this->gtagEnabledFromRow($row),
            'retention' => $this->retentionPolicy()->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'settings.write');
        $records = $this->factory->system('settings_platform');
        $existing = $records->all()[0] ?? null;
        $name = trim((string) ($payload['product_name'] ?? ($existing['product_name'] ?? 'CaptainPBX')));
        $logo = array_key_exists('logo_path', $payload)
            ? (isset($payload['logo_path']) ? (string) $payload['logo_path'] : null)
            : ($existing['logo_path'] ?? null);
        $row = [
            'product_name' => $name !== '' ? $name : 'CaptainPBX',
            'logo_path' => $logo,
            'timezone' => $this->timezone(),
            'language' => $this->language(),
            'gtag_enabled' => array_key_exists('gtag_enabled', $payload)
                ? $this->boolish($payload['gtag_enabled'])
                : $this->gtagEnabledFromRow($existing),
        ];
        if ($existing === null) {
            $records->insert($row);
        } else {
            $records->update((string) $existing['id'], $row);
        }
        if (isset($payload['retention']) && is_array($payload['retention'])) {
            $this->saveRetention($payload['retention']);
        }

        return $this->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function reclaim(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'settings.write');

        return $this->reclaimer->reclaim();
    }

    public function gtagEnabled(): bool
    {
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;

        return $this->gtagEnabledFromRow(is_array($row) ? $row : null);
    }

    public function gtagMeasurementId(): string
    {
        $id = getenv('CAPTAIN_GTAG_ID') ?: ($_ENV['CAPTAIN_GTAG_ID'] ?? 'G-L9S5G6DLBJ');

        return is_string($id) ? trim($id) : 'G-L9S5G6DLBJ';
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function gtagEnabledFromRow(?array $row): bool
    {
        if ($row === null || !array_key_exists('gtag_enabled', $row) || $row['gtag_enabled'] === null) {
            return true;
        }

        return $this->boolish($row['gtag_enabled']);
    }

    private function boolish(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function validLanguage(string $language): bool
    {
        return preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $language) === 1;
    }

    private function retentionPolicy(): RetentionPolicy
    {
        return RetentionPolicy::fromRow($this->factory->system(RetentionPolicy::TABLE)->all()[0] ?? null);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function saveRetention(array $payload): void
    {
        $current = $this->retentionPolicy();
        $enabled = array_key_exists('enabled', $payload)
            ? ($payload['enabled'] === true || $payload['enabled'] === 1 || $payload['enabled'] === '1' || $payload['enabled'] === 'true')
            : $current->enabled;
        $merged = new RetentionPolicy(
            $enabled,
            max(1, (int) ($payload['cdr_events_days'] ?? $current->cdrEventsDays)),
            max(1, (int) ($payload['cdr_records_days'] ?? $current->cdrRecordsDays)),
            max(1, (int) ($payload['cdr_report_daily_days'] ?? $current->cdrReportDailyDays)),
            max(1, (int) ($payload['audit_events_days'] ?? $current->auditEventsDays)),
            max(1, (int) ($payload['auth_login_events_days'] ?? $current->loginEventsDays)),
            max(1, (int) ($payload['cel_source_days'] ?? $current->celSourceDays)),
            max(1, min(1000, (int) ($payload['purge_batch_size'] ?? $current->purgeBatchSize))),
        );
        $records = $this->factory->system(RetentionPolicy::TABLE);
        $existing = $records->all()[0] ?? null;
        if ($existing === null) {
            $records->insert($merged->persistRow());
        } else {
            $records->update((string) $existing['id'], $merged->persistRow());
        }
    }
}
