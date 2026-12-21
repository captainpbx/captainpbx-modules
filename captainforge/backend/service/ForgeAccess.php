<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Identity;

/**
 * Captain Forge changes the whole phone system, so a permission is not enough:
 * the person must be a platform admin, whatever a custom role says.
 */
final class ForgeAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    public function read(): Identity
    {
        return $this->require('captainforge.read');
    }

    public function write(): Identity
    {
        $identity = $this->require('captainforge.write');
        if ($identity->platformReadonly) {
            throw new AccessDeniedException('platform.readonly');
        }

        return $identity;
    }

    private function require(string $permission): Identity
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, $permission);
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException($permission);
        }

        return $identity;
    }
}
