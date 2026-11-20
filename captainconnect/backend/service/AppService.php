<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\ApiToken\ApiTokenIssuer;

/**
 * Apps: one integration each, with plain-language abilities (behind them: API token access) and,
 * optionally, a webhook address for events.
 */
final class AppService
{
    /** Plain ability → API token access it grants. */
    public const ABILITIES = [
        'events' => ['connect_events' => 'read'],
        'lookup' => ['connect_lookup' => 'read'],
        'calls' => ['connect_calls' => 'write'],
        'listen' => ['connect_audio' => 'read'],
        'talk' => ['connect_audio' => 'write'],
        'data' => ['cdr' => 'read', 'recordings' => 'read', 'voicemail' => 'read'],
        'config' => ['extensions' => 'write', 'users' => 'write', 'groups' => 'write', 'ringgroups' => 'write', 'inbound' => 'write'],
    ];

    /** Starting points: they only pre-select abilities. */
    public const PURPOSES = [
        'crm' => ['events', 'lookup', 'calls'],
        'recording' => ['events', 'listen', 'data'],
        'assistant' => ['events', 'talk'],
        'reporting' => ['events', 'data'],
        'custom' => [],
    ];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ApiTokenIssuer $tokens,
        private readonly WebhookSender $sender,
        private readonly EventCatalog $catalog,
        private readonly SigningSecrets $secrets,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx): array
    {
        return array_map(fn (array $r): array => $this->present($r), $this->apps($ctx)->filter([], 'name'));
    }

    /** @return array<string, mixed> */
    public function row(TenantContext $ctx, string $id): array
    {
        $row = $this->apps($ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('App not found');
        }

        return $row;
    }

    /**
     * Creates the app and its key. The key and secret are returned once.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    public function create(TenantContext $ctx, array $p, string $who): array
    {
        $data = $this->validate($ctx, $p, null);
        $secret = self::newSecret();
        $token = $this->tokens->issue('Connect app: ' . $data['name'], self::access(self::json($data['abilities'])), 'Created by Captain Connect');
        $id = $this->apps($ctx)->insert($data + [
            'token_id' => $token['id'],
            'secret' => $this->secrets->seal($secret),
            'enabled' => 1,
            'created_by' => $who,
        ]);

        return ['app' => $this->present((array) $this->apps($ctx)->find($id)), 'credentials' => $this->credentials($token, $secret)];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    public function update(TenantContext $ctx, string $id, array $p): array
    {
        $old = $this->row($ctx, $id);
        $data = $this->validate($ctx, $p + $this->present($old), $id);
        $this->apps($ctx)->update($id, $data);
        if (json_decode((string) $data['abilities'], true) !== self::json($old['abilities'])) {
            // New abilities need a new key: the old one keeps its old access until it is replaced.
            return ['app' => $this->present((array) $this->apps($ctx)->find($id)), 'abilities_changed' => true];
        }

        return ['app' => $this->present((array) $this->apps($ctx)->find($id))];
    }

    /** New key (and optionally new signing secret); the old key stops working at once. */
    public function rotate(TenantContext $ctx, string $id, bool $secretToo): array
    {
        $row = $this->row($ctx, $id);
        if (($row['token_id'] ?? null) !== null) {
            $this->tokens->revoke((string) $row['token_id']);
        }
        $token = $this->tokens->issue('Connect app: ' . (string) $row['name'], self::access(self::json($row['abilities'])), 'Created by Captain Connect');
        $patch = ['token_id' => $token['id']];
        $secret = null;
        if ($secretToo) {
            $patch['prev_secret'] = (string) $row['secret'];
            $secret = self::newSecret();
            $patch['secret'] = $this->secrets->seal($secret);
        }
        $this->apps($ctx)->update($id, $patch);

        return ['app' => $this->present((array) $this->apps($ctx)->find($id)), 'credentials' => $this->credentials($token, $secret)];
    }

    public function setEnabled(TenantContext $ctx, string $id, bool $on): array
    {
        $this->row($ctx, $id);
        $this->apps($ctx)->update($id, ['enabled' => $on ? 1 : 0, 'failing_since' => null, 'last_error' => null]);

        return $this->present((array) $this->apps($ctx)->find($id));
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        $row = $this->row($ctx, $id);
        if (($row['token_id'] ?? null) !== null) {
            $this->tokens->revoke((string) $row['token_id']);
        }
        $this->apps($ctx)->forceDelete($id);
    }

    /**
     * Sends one sample event to the app's webhook now and returns what came back.
     *
     * @return array{ok: bool, http_code: int, latency_ms: int, error: string, body: string}
     */
    public function test(TenantContext $ctx, string $id, ?string $url = null): array
    {
        $row = $this->row($ctx, $id);
        $target = trim((string) ($url ?? $row['webhook_url'] ?? ''));
        if ($target === '') {
            throw new ValidationException(['webhook_url' => ['Enter the address first.']]);
        }
        self::assertUrl($target, 'webhook_url');
        $event = [
            'id' => 'evt_test_' . bin2hex(random_bytes(8)),
            'type' => 'app.test',
            'version' => 1,
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => ['message' => 'This is a test event from Captain Connect.', 'app' => (string) $row['name']],
        ];

        return $this->sender->send($target, (string) $this->secrets->open((string) $row['secret']), $event);
    }

    /** @return list<string> */
    public static function abilitiesOf(array $row): array
    {
        return self::json($row['abilities']);
    }

    /** @param list<string> $abilities @return array<string, string> */
    public static function access(array $abilities): array
    {
        $order = ['none' => 0, 'read' => 1, 'write' => 2, 'admin' => 3];
        $out = [];
        foreach ($abilities as $a) {
            foreach (self::ABILITIES[$a] ?? [] as $res => $level) {
                if (($order[$out[$res] ?? 'none']) < $order[$level]) {
                    $out[$res] = $level;
                }
            }
        }

        return $out;
    }

    public static function assertUrl(string $url, string $field): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['https', 'http', 'wss', 'ws'], true) || $host === '' || strlen($url) > 500) {
            throw new ValidationException([$field => ['Use a full address starting with https:// (or wss:// for live audio).']]);
        }
    }

    /** @return array<string, mixed> */
    private function validate(TenantContext $ctx, array $p, ?string $id): array
    {
        $errors = [];
        $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 128);
        if ($name === '') {
            $errors['name'][] = 'Give the app a name, for example "Our CRM".';
        } else {
            foreach ($this->apps($ctx)->where(['name' => $name]) as $r) {
                if ((string) $r['id'] !== (string) $id) {
                    $errors['name'][] = 'Another app already has this name.';
                }
            }
        }
        $purpose = (string) ($p['purpose'] ?? 'custom');
        if (!isset(self::PURPOSES[$purpose])) {
            $purpose = 'custom';
        }
        $abilities = array_values(array_unique(array_filter(array_map('strval', is_array($p['abilities'] ?? null) ? $p['abilities'] : []), static fn (string $a): bool => isset(self::ABILITIES[$a]))));
        if ($abilities === []) {
            $errors['abilities'][] = 'Choose at least one thing the app may do.';
        }
        $url = trim((string) ($p['webhook_url'] ?? ''));
        if ($url !== '') {
            try {
                self::assertUrl($url, 'webhook_url');
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }
        $types = array_values(array_filter(array_map('strval', is_array($p['event_types'] ?? null) ? $p['event_types'] : []), fn (string $t): bool => $this->catalog->has($t)));
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        sort($abilities);

        return [
            'name' => $name,
            'purpose' => $purpose,
            'abilities' => json_encode($abilities),
            'webhook_url' => $url === '' ? null : $url,
            'event_types' => json_encode($types),
            'mask_numbers' => filter_var($p['mask_numbers'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function present(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'purpose' => (string) $r['purpose'],
            'abilities' => self::json($r['abilities']),
            'webhook_url' => (string) ($r['webhook_url'] ?? ''),
            'event_types' => self::json($r['event_types']),
            'mask_numbers' => (bool) $r['mask_numbers'],
            'enabled' => (bool) $r['enabled'],
            'failing_since' => $r['failing_since'],
            'last_success_at' => $r['last_success_at'],
            'last_error' => (string) ($r['last_error'] ?? ''),
            'has_key' => ($r['token_id'] ?? null) !== null,
            'created_at' => (string) ($r['created_at'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private function credentials(array $token, ?string $secret): array
    {
        return [
            'refresh_token' => $token['refresh_token'],
            'access_token' => $token['access_token'],
            'expires_in' => $token['expires_in'],
            'signing_secret' => $secret,
        ];
    }

    /** @return list<string> */
    private static function json(mixed $v): array
    {
        $d = is_string($v) ? json_decode($v, true) : $v;

        return is_array($d) ? array_values(array_map('strval', $d)) : [];
    }

    private static function newSecret(): string
    {
        return 'whsec_' . base64_encode(random_bytes(32));
    }

    private function apps(TenantContext $ctx): Records
    {
        return $this->factory->tenant('captainconnect_apps', $ctx);
    }
}
