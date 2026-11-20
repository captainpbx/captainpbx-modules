<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Tests;

use CaptainPbx\Modules\Auth\Identity\IdentityProviderCatalog;
use PHPUnit\Framework\TestCase;

final class IdentityProvidersTest extends TestCase
{
    public function testPlaceholdersStayUnimplementedUntilTheirModuleBoots(): void
    {
        $catalog = new IdentityProviderCatalog([]);
        $byId = [];
        foreach ($catalog->all() as $provider) {
            $byId[$provider->id()] = $provider;
        }
        self::assertArrayNotHasKey('local', $byId);
        self::assertArrayNotHasKey('ldap', $byId);
        self::assertArrayNotHasKey('oidc', $byId);
        self::assertFalse($byId['mfa']->isImplemented());
        self::assertFalse($byId['webauthn']->isImplemented());
        self::assertSame(['mfa', 'webauthn'], array_keys($byId));
    }
}
