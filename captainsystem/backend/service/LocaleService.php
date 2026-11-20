<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\I18n\Catalog;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use DateTimeZone;
use Exception;

final class LocaleService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TimezoneApplyService $timezoneApply,
        private readonly SystemAgent $agent,
        private readonly Catalog $i18n,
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

        return $this->i18n->isKnown($language) ? $language : 'en';
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.read');

        return [
            'timezone' => $this->timezone(),
            'language' => $this->language(),
            'locales' => $this->i18n->locales(),
            'os_timezone' => $this->timezoneApply->osTimezone(),
            'agent' => $this->agentStatus(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.write');
        $records = $this->factory->system('settings_platform');
        $existing = $records->all()[0] ?? null;
        $timezone = array_key_exists('timezone', $payload)
            ? $this->normalizeTimezone((string) $payload['timezone'])
            : $this->timezone();
        $language = array_key_exists('language', $payload)
            ? $this->normalizeLanguage((string) $payload['language'])
            : $this->language();
        $row = [
            'product_name' => $existing['product_name'] ?? 'CaptainPBX',
            'logo_path' => $existing['logo_path'] ?? null,
            'timezone' => $timezone,
            'language' => $language,
        ];
        if ($existing === null) {
            $records->insert($row);
        } else {
            $records->update((string) $existing['id'], $row);
        }
        $apply = null;
        if (array_key_exists('timezone', $payload)) {
            $apply = $this->timezoneApply->apply($timezone);
            date_default_timezone_set($timezone);
        }

        $out = $this->get();
        if ($apply !== null) {
            $out['timezone_apply'] = $apply;
        }

        return $out;
    }

    /**
     * @return array{available: bool, ok: bool, message: string}
     */
    private function agentStatus(): array
    {
        $available = $this->agent->available();
        if (!$available) {
            return [
                'available' => false,
                'ok' => false,
                'message' => 'system-agent socket is not available',
            ];
        }
        $result = $this->agent->call('ping');

        return [
            'available' => true,
            'ok' => $result->ok,
            'message' => $result->ok
                ? $result->message
                : (string) ($result->error ?? 'ping failed'),
        ];
    }

    private function normalizeTimezone(string $timezone): string
    {
        $timezone = trim($timezone);
        if ($timezone === '') {
            throw new ValidationException(['timezone' => ['required']]);
        }
        try {
            new DateTimeZone($timezone);
        } catch (Exception) {
            throw new ValidationException(['timezone' => ['invalid']]);
        }

        return $timezone;
    }

    private function normalizeLanguage(string $language): string
    {
        $language = trim($language);
        if (!$this->i18n->isKnown($language)) {
            throw new ValidationException(['language' => ['invalid']]);
        }

        return $language;
    }
}
