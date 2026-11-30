<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Onboarding\Service;

use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\I18n\Catalog;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Ops\OperatorFirewall;
use CaptainPbx\CaptainCore\Security\AccountDirectory;
use CaptainPbx\CaptainCore\Security\AccountPreferences;
use CaptainPbx\CaptainCore\Security\AccountProvisioner;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use CaptainPbx\CaptainCore\Security\IdentityRefresher;
use CaptainPbx\CaptainCore\Security\PasswordAuthenticator;
use CaptainPbx\CaptainCore\Tenancy\TenantSelection;
use CaptainPbx\Modules\Onboarding\LicenseText;
use CaptainPbx\Modules\Onboarding\Module;
use DateTimeZone;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

final class OnboardingService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly AuthSession $session,
        private readonly Authorizer $authorizer,
        private readonly AccountProvisioner $provisioner,
        private readonly PasswordAuthenticator $authenticator,
        private readonly AccountDirectory $accounts,
        private readonly OperatorFirewall $firewall,
        private readonly TenantSelection $tenantSelection,
        private readonly IdentityRefresher $identityRefresher,
        private readonly AccountPreferences $preferences,
        private readonly Catalog $i18n,
        private readonly CsrfTokenManager $csrf,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{
     *   required: bool,
     *   completed: bool,
     *   seed_username: string,
     *   language: string,
     *   timezone: string,
     *   steps: array{
     *     license: array{done: bool, version: string, spdx: string, accepted_version: ?string, reaccept: bool},
     *     locale: array{done: bool},
     *     admin: array{done: bool, current_is_seed: bool},
     *     tenant: array{done: bool, count: int},
     *     shield: array{done: bool, reminded: bool, setup_needed: bool},
     *     extension: array{done: bool, skipped: bool, count: int}
     *   },
     *   firewall_nag: bool,
     *   client_ip: ?string,
     *   admin_allow: list<string>
     * }
     */
    public function status(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.read');

        $state = $this->stateRow();
        $completedAt = $this->nullableString($state['completed_at'] ?? null);
        $localeSetAt = $this->nullableString($state['locale_set_at'] ?? null);
        $shieldRemindedAt = $this->nullableString($state['shield_reminded_at'] ?? null);
        $extensionSkippedAt = $this->nullableString($state['extension_skipped_at'] ?? null);

        $seedAccount = $this->accounts->findByLogin(Module::SEED_USERNAME);
        $seedActive = $seedAccount !== null && (string) ($seedAccount['status'] ?? '') === 'active';
        $currentIsSeed = strtolower($identity->username) === Module::SEED_USERNAME;
        // Admin step is done only when the seed login is gone (disabled/absent).
        // Still logged in as seed → not done (must create a real admin first).
        $adminDone = !$seedActive && !$currentIsSeed;
        $localeDone = $localeSetAt !== null;
        $licenseAcceptedAt = $this->nullableString($state['license_accepted_at'] ?? null);
        $licenseAcceptedVersion = $this->nullableString($state['license_version'] ?? null);
        $licenseAccepted = $licenseAcceptedAt !== null;
        // Terms are only satisfied by the current version. A newer license sends
        // a completed appliance back to the license step, not through the whole wizard.
        $licenseDone = $licenseAccepted && $licenseAcceptedVersion === LicenseText::VERSION;

        $tenantCount = $this->factory->global('tenants_tenants')->count();
        $tenantDone = $tenantCount >= 1;

        $completed = $completedAt !== null;
        $isPlatformAdmin = $identity->isPlatformAdmin && !$identity->platformReadonly;
        // Hard-gate until Finish: never leave while seed captain is still usable,
        // even if completed_at was set by hand or a bug.
        // A view-only platform administrator never runs setup.
        $required = $isPlatformAdmin && (!$completed || $seedActive || $currentIsSeed || !$licenseDone);
        if ($required) {
            try {
                $this->firewall->ensureOperatorAccess();
            } catch (Throwable) {
                // Wizard must still load if the agent cannot apply yet.
            }
        }

        $fw = $this->firewall->snapshot();
        $setupNeeded = (bool) ($fw['setup_needed'] ?? true);
        $shieldDone = !$setupNeeded;
        $shieldReminded = $shieldRemindedAt !== null;

        $extensionCount = $this->extensionCount();
        $extensionSkipped = $extensionSkippedAt !== null;
        $extensionDone = $extensionCount >= 1 || $extensionSkipped;
        // Always nag in the header while Captain Shield still needs setup.
        $firewallNag = $isPlatformAdmin && $setupNeeded;

        $adminAllow = [];
        if (isset($fw['admin_allow']) && is_array($fw['admin_allow'])) {
            foreach ($fw['admin_allow'] as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $adminAllow[] = $entry;
                }
            }
        }

        return [
            'required' => $required,
            'completed' => $completed,
            'seed_username' => Module::SEED_USERNAME,
            'language' => $this->platformLanguage(),
            'timezone' => $this->platformTimezone(),
            'steps' => [
                'license' => [
                    'done' => $licenseDone,
                    'version' => LicenseText::VERSION,
                    'spdx' => LicenseText::SPDX,
                    'accepted_version' => $licenseAcceptedVersion,
                    'reaccept' => $completed && $licenseAccepted && !$licenseDone,
                ],
                'locale' => [
                    'done' => $localeDone,
                ],
                'admin' => [
                    'done' => $adminDone,
                    'current_is_seed' => $currentIsSeed,
                ],
                'tenant' => [
                    'done' => $tenantDone,
                    'count' => $tenantCount,
                ],
                'shield' => [
                    'done' => $shieldDone,
                    'reminded' => $shieldReminded,
                    'setup_needed' => $setupNeeded,
                ],
                'extension' => [
                    'done' => $extensionDone,
                    'skipped' => $extensionSkipped,
                    'count' => $extensionCount,
                ],
            ],
            'firewall_nag' => $firewallNag,
            'client_ip' => isset($fw['client_ip']) && is_string($fw['client_ip']) ? $fw['client_ip'] : null,
            'admin_allow' => $adminAllow,
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string, locale: array{language: string, timezone: string}}
     */
    public function saveLocale(string $language, string $timezone): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $language = trim($language);
        $timezone = trim($timezone);
        if ($language === '' || !$this->i18n->isKnown($language)) {
            throw new ValidationException(['language' => ['invalid']]);
        }
        if ($timezone === '') {
            throw new ValidationException(['timezone' => ['required']]);
        }
        try {
            new DateTimeZone($timezone);
        } catch (Exception) {
            throw new ValidationException(['timezone' => ['invalid']]);
        }

        // Persist platform locale without requiring Captain Bridge / system-agent.
        $records = $this->factory->system('settings_platform');
        $existing = $records->all()[0] ?? null;
        $row = [
            'product_name' => $existing['product_name'] ?? 'CaptainPBX',
            'logo_path' => $existing['logo_path'] ?? null,
            'timezone' => $timezone,
            'language' => $language,
            'gtag_enabled' => $existing['gtag_enabled'] ?? true,
        ];
        if ($existing === null) {
            $records->insert($row);
        } else {
            $records->update((string) $existing['id'], $row);
        }
        date_default_timezone_set($timezone);

        try {
            $this->preferences->save(['language' => $language]);
        } catch (Throwable) {
            // Account preference is best-effort; platform language already saved.
        }

        // Do NOT call system-agent timezone.set here: it reloads php-fpm mid-request
        // and drops the session (client then sees "Authentication required").
        // Platform timezone is already in settings_platform; OS apply stays in Captain Bridge.

        $this->patchState(['locale_set_at' => $this->now()]);

        return [
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
            'locale' => [
                'language' => $language,
                'timezone' => $timezone,
            ],
        ];
    }

    /**
     * @return array{user: array<string, mixed>, csrf: string, onboarding: array<string, mixed>}
     */
    public function replaceAdmin(Request $request, string $username, ?string $email, string $password): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $username = strtolower(trim($username));
        $email = $email !== null ? strtolower(trim($email)) : null;
        if ($email === '') {
            $email = null;
        }
        $errors = [];
        if ($username === '') {
            $errors['username'] = ['required'];
        } elseif ($username === Module::SEED_USERNAME) {
            $errors['username'] = ['reserved'];
        }
        if ($password === '') {
            $errors['password'] = ['required'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $this->provisioner->createPlatformAdmin($username, $email, $password);

        $seed = $this->accounts->findByLogin(Module::SEED_USERNAME);
        if ($seed !== null && (string) ($seed['status'] ?? '') === 'active') {
            $this->provisioner->setAccountStatus((string) $seed['id'], 'disabled');
        }

        $user = $this->authenticator->login($request, $username, $password);
        $this->patchState(['seed_retired_at' => $this->now()]);

        return [
            'user' => $user,
            'csrf' => $this->csrf->token(),
            'onboarding' => $this->status(),
        ];
    }

    /**
     * @param array{admin_ips?: list<mixed>, countries?: list<mixed>} $payload
     * @return array{firewall: array<string, mixed>, onboarding: array<string, mixed>, csrf: string}
     */
    public function shieldSetup(array $payload): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $adminIps = $payload['admin_ips'] ?? [];
        if (!is_array($adminIps)) {
            throw new ConflictException('admin_ips must be a list');
        }
        $countries = $payload['countries'] ?? [];
        if (!is_array($countries)) {
            throw new ConflictException('countries must be a list');
        }
        $countryList = [];
        foreach ($countries as $code) {
            $countryList[] = strtoupper(trim((string) $code));
        }
        $countryList = array_values(array_filter($countryList, static fn (string $c): bool => $c !== ''));
        if ($countryList === []) {
            throw new ValidationException(['countries' => ['required']]);
        }

        $adminAllow = [];
        foreach ($adminIps as $ip) {
            $trimmed = trim((string) $ip);
            if ($trimmed !== '') {
                $adminAllow[] = $trimmed;
            }
        }
        foreach ($this->firewall->operatorAccessEntries() as $entry) {
            $adminAllow[] = $entry;
        }
        $adminAllow = array_values(array_unique($adminAllow));
        if ($adminAllow === []) {
            throw new ValidationException(['admin_ips' => ['required']]);
        }

        $firewall = $this->firewall->completeSetup([
            'have_console' => false,
            'include_client_ip' => true,
            'admin_allow' => $adminAllow,
            'sip_allow' => [],
            'geo' => [
                'mode' => 'allow',
                'admin_countries' => $countryList,
                'sip_countries' => $countryList,
            ],
        ]);

        return [
            'firewall' => $firewall,
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string}
     */
    public function remindShield(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $status = $this->status();
        if (!$status['steps']['admin']['done']) {
            throw new ConflictException('Finish the admin step before skipping Captain Shield');
        }

        $this->patchState(['shield_reminded_at' => $this->now()]);

        return [
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string}
     */
    public function skipExtension(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $this->patchState(['extension_skipped_at' => $this->now()]);

        return [
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string, require_login: true, login_username: string}
     */
    public function complete(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }
        $loginUsername = $identity->username;

        $status = $this->status();
        $licenseDone = $status['steps']['license']['done'];
        $adminDone = $status['steps']['admin']['done'];
        // Organization and Captain Shield are applied by the wizard before this
        // call. A failed step must not trap the operator here - they sign in
        // and fix that setting. License and the new administrator are required.
        if (!$licenseDone || !$adminDone) {
            throw new ConflictException('Onboarding steps are incomplete');
        }
        if ($status['steps']['admin']['current_is_seed']) {
            throw new ConflictException('Create a new platform admin and retire the seed captain account first');
        }
        $seedAccount = $this->accounts->findByLogin(Module::SEED_USERNAME);
        $seedActive = $seedAccount !== null && (string) ($seedAccount['status'] ?? '') === 'active';
        if ($seedActive) {
            throw new ConflictException('Create a new platform admin and retire the seed captain account first');
        }

        // Sync & Apply is its own wizard step so a failure is visible and does
        // not block sign-in. The operator can run it again after login.
        $this->patchState(['completed_at' => $this->now()]);
        try {
            $this->tenantSelection->select(null);
            $this->identityRefresher->refreshIdentity(null);
        } catch (Throwable) {
            // Finish still succeeds; the operator signs in again on the login page.
        }

        $onboarding = $this->status();
        $this->authenticator->logout();

        return [
            'onboarding' => $onboarding,
            'csrf' => $this->csrf->token(),
            'require_login' => true,
            'login_username' => $loginUsername,
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string}
     */
    public function restart(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }

        $this->patchState([
            'completed_at' => null,
            'shield_reminded_at' => null,
            'locale_set_at' => null,
        ]);

        return [
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stateRow(): array
    {
        $records = $this->factory->global('onboarding_state');
        $existing = $records->all()[0] ?? null;
        if ($existing !== null) {
            return $existing;
        }

        $id = $records->insert(['version' => '1']);

        return $records->find($id) ?? [
            'id' => $id,
            'completed_at' => null,
            'seed_retired_at' => null,
            'shield_reminded_at' => null,
            'extension_skipped_at' => null,
            'locale_set_at' => null,
            'version' => '1',
        ];
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function patchState(array $patch): void
    {
        $row = $this->stateRow();
        $this->factory->global('onboarding_state')->update((string) $row['id'], $patch);
    }

    private function platformLanguage(): string
    {
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        $language = is_string($row['language'] ?? null) && $row['language'] !== ''
            ? (string) $row['language']
            : 'en';

        return $this->i18n->isKnown($language) ? $language : 'en';
    }

    private function platformTimezone(): string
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

    /**
     * @return array{version: string, spdx: string, text: string}
     */
    public function licenseDocument(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.read');

        return [
            'version' => LicenseText::VERSION,
            'spdx' => LicenseText::SPDX,
            'text' => LicenseText::load(),
        ];
    }

    /**
     * @return array{onboarding: array<string, mixed>, csrf: string}
     */
    public function acceptLicense(bool $accepted): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'onboarding.write');
        if (!$identity->isPlatformAdmin) {
            throw new AccessDeniedException('onboarding.write');
        }
        if (!$accepted) {
            throw new ValidationException(['accepted' => ['required']]);
        }

        $this->patchState([
            'license_accepted_at' => $this->now(),
            'license_version' => LicenseText::VERSION,
            'license_accepted_by_id' => $identity->id,
            'license_accepted_by' => $identity->username,
        ]);

        return [
            'onboarding' => $this->status(),
            'csrf' => $this->csrf->token(),
        ];
    }

    private function extensionCount(): int
    {
        $total = 0;
        foreach ($this->factory->global('tenants_tenants')->all() as $tenant) {
            $id = (string) ($tenant['id'] ?? '');
            if ($id === '') {
                continue;
            }
            try {
                $ctx = TenantContext::forTenant($id);
                $total += $this->factory->tenant('extensions_extensions', $ctx)->count();
            } catch (\Throwable) {
                // Table may be missing if extensions module is not installed.
            }
        }

        return $total;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s.u');
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
