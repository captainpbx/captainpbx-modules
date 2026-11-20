<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;

/** One row of settings per organization. */
final class CodeSettings
{
    private const DEFAULTS = [
        'organization_name' => '',
        'default_voice' => '',
        'language' => 'en',
        'alert_email' => '',
        'open_warning_minutes' => 60,
        'test_extension' => '',
    ];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ExtensionLookup $extensions,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx): array
    {
        $row = $this->factory->tenant('captaincode_settings', $ctx)->all()[0] ?? null;
        $out = self::DEFAULTS;
        if ($row !== null) {
            foreach (array_keys(self::DEFAULTS) as $k) {
                $out[$k] = is_int(self::DEFAULTS[$k]) ? (int) $row[$k] : (string) ($row[$k] ?? '');
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    public function save(TenantContext $ctx, array $p): array
    {
        $cur = $this->get($ctx);
        $next = [
            'organization_name' => mb_substr(trim((string) ($p['organization_name'] ?? $p['hospital_name'] ?? $cur['organization_name'])), 0, 128),
            'default_voice' => mb_substr(trim((string) ($p['default_voice'] ?? $cur['default_voice'])), 0, 64),
            'language' => preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', (string) ($p['language'] ?? $cur['language'])) === 1 ? (string) ($p['language'] ?? $cur['language']) : 'en',
            'alert_email' => trim((string) ($p['alert_email'] ?? $cur['alert_email'])),
            'open_warning_minutes' => (int) ($p['open_warning_minutes'] ?? $cur['open_warning_minutes']),
            'test_extension' => trim((string) ($p['test_extension'] ?? $cur['test_extension'])),
        ];
        $errors = [];
        if ($next['alert_email'] !== '' && filter_var($next['alert_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['alert_email'][] = 'Enter a valid email address, or leave it empty.';
        }
        if ($next['open_warning_minutes'] < 5 || $next['open_warning_minutes'] > 1440) {
            $errors['open_warning_minutes'][] = 'Use 5 to 1440 minutes.';
        }
        if ($next['test_extension'] !== '' && $this->extensions->idByNumber((string) $ctx->tenantId(), $next['test_extension']) === null) {
            $errors['test_extension'][] = 'No extension with that number in this organization.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $rows = $this->factory->tenant('captaincode_settings', $ctx);
        $existing = $rows->all()[0] ?? null;
        $data = $next;
        foreach (['organization_name', 'default_voice', 'alert_email', 'test_extension'] as $k) {
            $data[$k] = $data[$k] === '' ? null : $data[$k];
        }
        if ($existing === null) {
            $rows->insert($data);
        } else {
            $rows->update((string) $existing['id'], $data);
        }
        $this->apply->markPending();

        return $this->get($ctx);
    }
}
