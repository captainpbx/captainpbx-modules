<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

use CaptainPbx\CaptainCore\Http\SessionSurface;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Security\UserExtensionScope;
use CaptainPbx\CaptainCore\Telephony\CallRecordScope;
use Symfony\Component\HttpFoundation\RequestStack;

final class OwnCallRecordScope implements CallRecordScope
{
    public function __construct(
        private readonly UserExtensionScope $extensions,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function restrictToOwn(Identity $identity): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null && SessionSurface::fromRequest($request) === SessionSurface::Portal) {
            return true;
        }
        if ($identity->isPlatformAdmin) {
            return false;
        }
        if (in_array('extensions.write', $identity->permissions, true)) {
            return false;
        }
        if (in_array('cdr.export', $identity->permissions, true)) {
            return false;
        }

        return in_array('cdr.read', $identity->permissions, true);
    }

    public function ownNumbers(string $userId): array
    {
        return $this->extensions->ownNumbers($userId);
    }
}
