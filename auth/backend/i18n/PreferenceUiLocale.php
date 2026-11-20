<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\I18n;

use CaptainPbx\Modules\Auth\Account\PreferenceRepository;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\I18n\UiLocaleOverride;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Signed-in view locale from the identity preference bag. Does not write the appliance setting.
 */
final class PreferenceUiLocale implements UiLocaleOverride
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly AuthSession $session,
        private readonly PreferenceRepository $preferences,
        private readonly UserIdentityDirectory $userIdentities,
    ) {
    }

    public function locale(): ?string
    {
        if ($this->requests->getCurrentRequest() === null) {
            return null;
        }
        try {
            $identity = $this->session->identity();
        } catch (SessionNotFoundException) {
            return null;
        }
        if ($identity === null || !Ulid::isValid($identity->id)) {
            return null;
        }
        $accountId = $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
        $language = $this->preferences->forAccount($accountId)['language'] ?? '';
        if (!is_string($language) || $language === '' || $language === 'default') {
            return null;
        }

        return $language;
    }
}
