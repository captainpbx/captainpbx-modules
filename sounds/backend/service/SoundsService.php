<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\SoundLanguageLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class SoundsService implements SoundLanguageLookup
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return array{languages: list<array{code: string, installed: bool}>, default_language: string, sounds_root: string} */
    public function overview(): array
    {
        $this->auth('sounds.read');
        $ctx = $this->current->requireTenant();

        return [
            'languages' => $this->installedLanguages(),
            'default_language' => $this->tenantDefaultLanguage($ctx),
            'sounds_root' => $this->soundsRoot(),
        ];
    }

    /** @param array<string, mixed> $payload @return array{default_language: string} */
    public function setDefaultLanguage(array $payload): array
    {
        $this->auth('sounds.admin');
        $ctx = $this->current->requireTenant();
        $lang = strtolower(trim((string) ($payload['default_language'] ?? '')));
        if (preg_match('/^[a-z]{2}(?:_[a-z]{2})?$/', $lang) !== 1) {
            throw new ValidationException(['default_language' => ['invalid']]);
        }
        $installed = array_column($this->installedLanguages(), 'code');
        if ($installed !== [] && !in_array($lang, $installed, true) && $lang !== 'en') {
            // Allow setting even if pack missing on this host (dev / partial ISO).
        }
        $rows = $this->factory->tenant('sounds_tenant_settings', $ctx)->all();
        if ($rows === []) {
            $this->factory->tenant('sounds_tenant_settings', $ctx)->insert([
                'default_language' => $lang,
            ]);
        } else {
            $this->factory->tenant('sounds_tenant_settings', $ctx)->update((string) $rows[0]['id'], [
                'default_language' => $lang,
            ]);
        }
        // Mirror onto tenants_tenants.language for appliance consumers.
        $tenantId = $ctx->tenantId();
        $this->factory->global('tenants_tenants')->update($tenantId, ['language' => $lang]);
        $this->apply->markPending();

        return ['default_language' => $lang];
    }

    public function tenantDefaultLanguage(TenantContext $context): string
    {
        $rows = $this->factory->tenant('sounds_tenant_settings', $context)->all();
        if ($rows !== [] && is_string($rows[0]['default_language'] ?? null) && $rows[0]['default_language'] !== '') {
            return (string) $rows[0]['default_language'];
        }
        $tenant = $this->factory->global('tenants_tenants')->find($context->tenantId());
        $lang = is_string($tenant['language'] ?? null) ? (string) $tenant['language'] : 'en';

        return $lang !== '' ? $lang : 'en';
    }

    public function installedLanguages(): array
    {
        $root = $this->soundsRoot();
        $out = [];
        // @ - open_basedir / missing path must not become ErrorException under APP_DEBUG.
        if (!@is_dir($root)) {
            return [['code' => 'en', 'installed' => false]];
        }
        foreach (@scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $path = $root . '/' . $entry;
            if (!@is_dir($path)) {
                continue;
            }
            if (preg_match('/^[a-z]{2}(?:_[a-zA-Z]{2})?$/', $entry) !== 1) {
                continue;
            }
            $out[] = ['code' => strtolower($entry), 'installed' => true];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        if ($out === []) {
            $out[] = ['code' => 'en', 'installed' => false];
        }

        return $out;
    }

    private function soundsRoot(): string
    {
        $env = getenv('CAPTAIN_ASTERISK_SOUNDS');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }

        // Appliance Asterisk astdatadir is /var/lib/asterisk (not Debian /usr/share).
        return '/var/lib/asterisk/sounds';
    }

    private function auth(string $permission): void
    {
        $identity = $this->session->requireIdentity();
        $alts = match ($permission) {
            'sounds.read' => ['sounds.read', 'prompts.read', 'announcements.read'],
            'sounds.write', 'sounds.admin' => ['sounds.write', 'sounds.admin', 'prompts.write', 'prompts.admin', 'announcements.write'],
            default => [$permission],
        };
        foreach ($alts as $alt) {
            if ($this->authorizer->can($identity, $alt)) {
                return;
            }
        }
        $this->authorizer->authorize($identity, $permission);
    }
}
