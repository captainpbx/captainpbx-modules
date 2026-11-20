<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Identity;

use CaptainPbx\CaptainCore\Security\Identity\IdentityProvider;
use CaptainPbx\CaptainCore\Security\Identity\UnimplementedIdentityProvider;

/**
 * Local password plus Captain Auth placeholders (MFA / WebAuthn).
 */
final class IdentityProviderCatalog
{
    /**
     * @param iterable<IdentityProvider> $providers
     */
    public function __construct(
        private readonly iterable $providers,
    ) {
    }

    /**
     * @return list<IdentityProvider>
     */
    public function all(): array
    {
        $byId = [];
        foreach ($this->providers as $provider) {
            $byId[$provider->id()] = $provider;
        }
        foreach ($this->placeholders() as $placeholder) {
            if (!isset($byId[$placeholder->id()])) {
                $byId[$placeholder->id()] = $placeholder;
            }
        }
        $order = ['local', 'mfa', 'webauthn'];
        $out = [];
        foreach ($order as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $provider) {
            $out[] = $provider;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        $out = [];
        foreach ($this->all() as $provider) {
            $out[] = [
                'id' => $provider->id(),
                'label' => $provider->label(),
                'implemented' => $provider->isImplemented(),
                'kind' => $provider->kind(),
                'tenant_scoped' => $provider->tenantScoped(),
            ];
        }

        return $out;
    }

    /**
     * @return list<IdentityProvider>
     */
    private function placeholders(): array
    {
        return [
            new UnimplementedIdentityProvider('mfa', 'MFA', IdentityProvider::KIND_PASSWORD, false),
            new UnimplementedIdentityProvider('webauthn', 'WebAuthn', IdentityProvider::KIND_PASSWORD, false),
        ];
    }
}
