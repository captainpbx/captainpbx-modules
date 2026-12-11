<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Tenants\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Database\Validation\Validator;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\IdentityRefresher;
use CaptainPbx\CaptainCore\Security\LinkedUserDirectory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantAccessList;
use CaptainPbx\CaptainCore\Tenancy\TenantAuthorization;
use CaptainPbx\CaptainCore\Tenancy\TenantNotFoundException;
use CaptainPbx\CaptainCore\Tenancy\TenantDataPurge;
use CaptainPbx\CaptainCore\Tenancy\TenantSelection;
use CaptainPbx\CaptainCore\Tenancy\TenantProvisioner;
use CaptainPbx\CaptainCore\Tenancy\TenantSip;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Telephony\SipIdentityRemap;
use CaptainPbx\Modules\Tenants\Repository\TenantRepository;
use DateTimeZone;
use Exception;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;

final class TenantService implements TenantProvisioner
{
    private const RESERVED_SLUGS = [
        'system',
        'platform',
        'asterisk',
        'default',
        'public',
        'captain',
        'admin',
        'core',
    ];

    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly RecordsFactory $factory,
        private readonly Validator $validator,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TenantAuthorization $tenantAuthz,
        private readonly TenantSelection $selection,
        private readonly CurrentTenant $current,
        private readonly TransactionManager $tx,
        private readonly IdentityRefresher $identity,
        private readonly TenantAccessList $accessList,
        private readonly SipIdentityRemap $sipIdentities,
        private readonly ApplyState $applyState,
        private readonly LinkedUserDirectory $linkedUsers,
        private readonly TenantDataPurge $tenantData,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'tenants.read');
        if ($identity->isPlatformAdmin) {
            return array_map($this->publicRow(...), $this->tenants->all());
        }
        $out = [];
        foreach ($this->accessList->tenantIdsFor($identity->id) as $id) {
            $row = $this->tenants->find($id);
            if ($row !== null) {
                $out[] = $this->publicRow($row);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'tenants.read');
        $row = $this->require($id);
        $this->tenantAuthz->assertCanUseTenant($identity, $id);

        return $this->publicRow($row);
    }

    /**
     * @return array{id: string, name: string, slug: string}|null
     */
    public function findByName(string $name): ?array
    {
        $want = $this->nameKey($name);
        if ($want === '') {
            return null;
        }
        foreach ($this->tenants->all() as $row) {
            if ($this->nameKey((string) ($row['name'] ?? '')) === $want) {
                return ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'slug' => (string) $row['slug']];
            }
        }

        return null;
    }

    /**
     * Opens the organization for a full-system import. An organization with the same name is reused, so starting
     * an import over does not create another copy. A new one gets high limits so the import is never capped;
     * a platform admin can lower them afterwards.
     *
     * @return array{id: string, name: string, slug: string, reused: bool}
     */
    public function provision(string $name): array
    {
        $existing = $this->findByName($name);
        if ($existing !== null) {
            return $existing + ['reused' => true];
        }
        $base = $this->slugFromName($name);
        for ($i = 0; $i < 40; $i++) {
            $slug = $i === 0 ? $base : substr($base, 0, 58) . '-' . ($i + 1);
            try {
                $row = $this->create([
                    'name' => $name,
                    'slug' => $slug,
                    'max_users' => 100000,
                    'max_extensions' => 100000,
                    'max_devices' => 100000,
                    'max_supervisors' => 100000,
                    'max_concurrent_calls' => 10000,
                    'voicemail_max_mb' => 102400,
                ], true);

                return [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'slug' => (string) $row['slug'],
                    'reused' => false,
                ];
            } catch (ValidationException $e) {
                $errors = $e->errors();
                if (!isset($errors['slug']) && !isset($errors['sip_domain'])) {
                    throw $e;
                }
            }
        }

        throw new ValidationException(['slug' => ['unique']]);
    }

    private function nameKey(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, bool $authorize = true): array
    {
        if ($authorize) {
            $this->authorizer->authorize($this->session->requireIdentity(), 'tenants.write');
        }
        $data = $this->normalize($payload, true);
        $this->assertUniqueIdentity($data, null);
        $id = $this->tx->run(function () use ($data): string {
            return $this->tenants->insert([
                'id' => Ulid::generate(),
                'name' => $data['name'],
                'slug' => $data['slug'],
                'status' => $data['status'],
                'timezone' => $data['timezone'],
                'language' => $data['language'],
                'settings' => $data['settings'],
                'sip_domain' => $data['sip_domain'],
                'short_code' => $data['short_code'],
                'max_users' => $data['max_users'],
                'max_extensions' => $data['max_extensions'],
                'max_supervisors' => $data['max_supervisors'],
                'max_devices' => $data['max_devices'],
                'max_concurrent_calls' => $data['max_concurrent_calls'],
                'max_outbound_calls' => $data['max_outbound_calls'],
                'voicemail_max_mb' => $data['voicemail_max_mb'],
                'cdr_records_days' => $data['cdr_records_days'],
                'recordings_days' => $data['recordings_days'],
                'accept_unidentified_sip' => $data['accept_unidentified_sip'] ? 1 : 0,
            ]);
        });

        return $this->publicRow($this->require($id));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'tenants.write');
        $this->tenantAuthz->assertCanUseTenant($identity, $id);
        $existing = $this->require($id);
        $data = $this->normalize($payload, false, $existing, $identity->isPlatformAdmin);
        $this->assertUniqueIdentity($data, $id);
        $this->assertCapsNotBelowUsage($id, $data);
        $oldDomain = strtolower(trim($this->tenants->sipDomainOf($existing)));
        $oldAccept = $this->asFlag($existing['accept_unidentified_sip'] ?? 0);
        $this->tenants->update($id, [
            'name' => $data['name'],
            'slug' => $data['slug'],
            'timezone' => $data['timezone'],
            'language' => $data['language'],
            'settings' => $data['settings'],
            'sip_domain' => $data['sip_domain'],
            'short_code' => $data['short_code'],
            'max_users' => $data['max_users'],
            'max_extensions' => $data['max_extensions'],
            'max_supervisors' => $data['max_supervisors'],
            'max_devices' => $data['max_devices'],
            'max_concurrent_calls' => $data['max_concurrent_calls'],
            'max_outbound_calls' => $data['max_outbound_calls'],
            'voicemail_max_mb' => $data['voicemail_max_mb'],
            'cdr_records_days' => $data['cdr_records_days'],
            'recordings_days' => $data['recordings_days'],
            'accept_unidentified_sip' => $data['accept_unidentified_sip'] ? 1 : 0,
        ]);
        if ($oldDomain !== $data['sip_domain']) {
            $this->sipIdentities->remapTenantSipDomain($id, $oldDomain, $data['sip_domain']);
            $this->applyState->markPending();
        } elseif ($oldAccept !== $data['accept_unidentified_sip']) {
            $this->applyState->markPending();
        }

        return $this->publicRow($this->require($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function setStatus(string $id, string $status): array
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'tenants.write');
        $this->tenantAuthz->assertCanUseTenant($identity, $id);
        $this->require($id);
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new ValidationException(['status' => ['invalid']]);
        }
        $this->tenants->update($id, ['status' => $status]);

        return $this->publicRow($this->require($id));
    }

    public function delete(string $id): void
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'tenants.write');
        $this->tenantAuthz->assertCanUseTenant($identity, $id);
        $this->require($id);
        $previous = $this->current->context()->tenantIdOrNull();
        $this->session->establishRequest($identity, $id);
        $ctx = TenantContext::forTenant($id);
        $importJobs = $this->tenantData->importJobIds($id);
        $this->tx->run(function () use ($id, $ctx): void {
            $people = [];
            foreach ($this->factory->tenant('users_user_tenants', $ctx)->all() as $row) {
                $userId = trim((string) ($row['user_id'] ?? ''));
                if ($userId === '') {
                    continue;
                }
                if ($this->factory->global('users_user_platform_roles')->where(['user_id' => $userId]) !== []) {
                    continue;
                }
                $people[] = $userId;
            }
            foreach ($people as $userId) {
                $this->linkedUsers->purgeFromTenant($userId);
            }
            $this->tenantData->purge($id);
            $this->factory->global('tenants_tenants')->delete($id);
        });
        $this->tenantData->removeMedia($id);
        $this->tenantData->removeImportJobDirs($importJobs);
        if ($previous === null || $previous === $id) {
            try {
                $this->selection->select(null);
                $this->identity->refreshIdentity(null);
            } catch (SessionNotFoundException) {
                // A request-scoped identity has no browser session to clear.
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function select(?string $tenantId): array
    {
        $identity = $this->session->requireIdentity();
        if ($tenantId === null || $tenantId === '') {
            if (!$identity->isPlatformAdmin) {
                throw new AccessDeniedException('tenants.select');
            }
            $this->selection->select(null);
            $this->identity->refreshIdentity(null);

            return $this->contextFromTenantId(null);
        }
        if (!Ulid::isValid($tenantId)) {
            throw new ValidationException(['tenant_id' => ['ulid']]);
        }
        $this->require($tenantId);
        $this->tenantAuthz->assertCanUseTenant($identity, $tenantId);
        $this->selection->select($tenantId);
        $this->identity->refreshIdentity($tenantId);

        return $this->contextFromTenantId($tenantId);
    }

    /**
     * @return array<string, mixed>
     */
    public function contextPayload(): array
    {
        return $this->contextFromTenantId($this->current->snapshot()['tenant_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function contextFromTenantId(?string $tenantId): array
    {
        $identity = $this->session->requireIdentity();
        $tenant = null;
        if (is_string($tenantId) && $tenantId !== '') {
            $row = $this->tenants->find($tenantId);
            $tenant = $row !== null ? $this->publicRow($row) : null;
        }
        $selectable = [];
        if ($identity->isPlatformAdmin) {
            $selectable = array_map($this->publicRow(...), $this->tenants->all());
        } else {
            foreach ($this->accessList->tenantIdsFor($identity->id) as $id) {
                $row = $this->tenants->find($id);
                if ($row !== null) {
                    $selectable[] = $this->publicRow($row);
                }
            }
        }

        return [
            'scope' => $tenant === null ? 'system' : 'tenant',
            'tenant' => $tenant,
            'selectable' => $selectable,
            'sip_base' => TenantSip::sipBase(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function require(string $id): array
    {
        if (!Ulid::isValid($id)) {
            throw TenantNotFoundException::forId($id);
        }
        $row = $this->tenants->find($id);
        if ($row === null) {
            throw TenantNotFoundException::forId($id);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @return array{
     *     name: string,
     *     slug: string,
     *     status: string,
     *     timezone: string,
     *     language: string,
     *     settings: string,
     *     sip_domain: string,
     *     short_code: string,
     *     max_users: int,
     *     max_extensions: int,
     *     max_supervisors: int,
     *     max_devices: int,
     *     max_concurrent_calls: int,
     *     max_outbound_calls: int,
     *     voicemail_max_mb: int,
     *     cdr_records_days: int|null,
     *     recordings_days: int|null,
     *     accept_unidentified_sip: bool
     * }
     */
    private function normalize(
        array $payload,
        bool $creating,
        ?array $existing = null,
        bool $platformAdmin = true,
    ): array {
        $name = trim((string) ($payload['name'] ?? $existing['name'] ?? ''));
        $slug = strtolower(trim((string) ($payload['slug'] ?? $existing['slug'] ?? '')));
        $status = (string) ($payload['status'] ?? $existing['status'] ?? 'active');
        [$timezone, $language] = $this->platformLocale();
        $this->validator->assert(
            ['name' => $name, 'slug' => $slug],
            ['name' => ['required', 'string'], 'slug' => ['required', 'string']],
        );
        if (strlen($name) > 128) {
            throw new ValidationException(['name' => ['too_long']]);
        }
        if (!preg_match('/^[a-z][a-z0-9-]{0,62}$/', $slug) || str_ends_with($slug, '-')) {
            throw new ValidationException(['slug' => ['format']]);
        }
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw new ValidationException(['slug' => ['reserved']]);
        }
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new ValidationException(['status' => ['invalid']]);
        }
        $settings = $existing['settings'] ?? '{}';
        if (!is_string($settings) || $settings === '') {
            $settings = '{}';
        }

        $sipDomain = strtolower(trim((string) ($payload['sip_domain'] ?? '')));
        if ($sipDomain === '') {
            if ($creating) {
                if (TenantSip::sipBase() === '') {
                    throw new ValidationException(['sip_domain' => ['required']]);
                }
                $sipDomain = TenantSip::defaultDomain($slug);
            } else {
                $sipDomain = $this->tenants->sipDomainOf($existing ?? ['slug' => $slug]);
            }
        }
        if (!$this->validSipDomain($sipDomain)) {
            throw new ValidationException(['sip_domain' => ['format']]);
        }

        $shortCode = trim((string) ($payload['short_code'] ?? ''));
        if ($shortCode === '') {
            $shortCode = $creating
                ? $this->nextShortCode()
                : $this->tenants->shortCodeOf($existing ?? []);
        }
        if ($shortCode === '' || !preg_match('/^[0-9]{2,4}$/', $shortCode)) {
            throw new ValidationException(['short_code' => ['format']]);
        }

        $license = $existing !== null ? $this->tenants->license((string) $existing['id']) : [
            'max_users' => TenantSip::DEFAULT_MAX_USERS,
            'max_extensions' => TenantSip::DEFAULT_MAX_EXTENSIONS,
            'max_supervisors' => TenantSip::DEFAULT_MAX_SUPERVISORS,
            'max_devices' => TenantSip::DEFAULT_MAX_DEVICES,
            'max_concurrent_calls' => TenantSip::DEFAULT_MAX_CONCURRENT_CALLS,
            'max_outbound_calls' => 0,
            'voicemail_max_mb' => TenantSip::DEFAULT_VOICEMAIL_MAX_MB,
        ];
        if ($platformAdmin) {
            $maxUsers = $this->optionalPositiveInt($payload, 'max_users', $license['max_users'], TenantSip::DEFAULT_MAX_USERS);
            $maxExtensions = $this->optionalPositiveInt($payload, 'max_extensions', $license['max_extensions'], TenantSip::DEFAULT_MAX_EXTENSIONS);
            $maxSupervisors = $this->optionalPositiveInt($payload, 'max_supervisors', $license['max_supervisors'] ?? TenantSip::DEFAULT_MAX_SUPERVISORS, TenantSip::DEFAULT_MAX_SUPERVISORS);
            $maxDevices = $this->optionalPositiveInt($payload, 'max_devices', $license['max_devices'], TenantSip::DEFAULT_MAX_DEVICES);
            $maxConcurrent = $this->optionalPositiveInt(
                $payload,
                'max_concurrent_calls',
                $license['max_concurrent_calls'],
                TenantSip::DEFAULT_MAX_CONCURRENT_CALLS,
            );
            $maxOutbound = $this->optionalNonNegativeInt(
                $payload,
                'max_outbound_calls',
                (int) ($existing['max_outbound_calls'] ?? 0),
            );
            $voicemailMaxMb = $this->optionalPositiveInt(
                $payload,
                'voicemail_max_mb',
                $license['voicemail_max_mb'],
                TenantSip::DEFAULT_VOICEMAIL_MAX_MB,
            );
            $cdrDays = $this->optionalNullableDays($payload, 'cdr_records_days', $existing['cdr_records_days'] ?? null);
            $recDays = $this->optionalNullableDays($payload, 'recordings_days', $existing['recordings_days'] ?? null);
        } else {
            $maxUsers = $license['max_users'];
            $maxExtensions = $license['max_extensions'];
            $maxSupervisors = $license['max_supervisors'] ?? TenantSip::DEFAULT_MAX_SUPERVISORS;
            $maxDevices = $license['max_devices'];
            $maxConcurrent = $license['max_concurrent_calls'];
            $maxOutbound = (int) ($existing['max_outbound_calls'] ?? 0);
            $voicemailMaxMb = $license['voicemail_max_mb'];
            $cdrDays = isset($existing['cdr_records_days']) && $existing['cdr_records_days'] !== null && $existing['cdr_records_days'] !== ''
                ? (int) $existing['cdr_records_days']
                : null;
            $recDays = isset($existing['recordings_days']) && $existing['recordings_days'] !== null && $existing['recordings_days'] !== ''
                ? (int) $existing['recordings_days']
                : null;
            $sipDomain = $this->tenants->sipDomainOf($existing ?? ['slug' => $slug, 'sip_domain' => $sipDomain]);
            $shortCode = $this->tenants->shortCodeOf($existing ?? ['short_code' => $shortCode]);
        }

        $acceptUnidentified = false;
        if ($creating) {
            $acceptUnidentified = $platformAdmin && $this->asFlag($payload['accept_unidentified_sip'] ?? false);
        } elseif ($platformAdmin && array_key_exists('accept_unidentified_sip', $payload)) {
            $acceptUnidentified = $this->asFlag($payload['accept_unidentified_sip']);
        } else {
            $acceptUnidentified = $this->asFlag($existing['accept_unidentified_sip'] ?? 0);
        }

        return [
            'name' => $name,
            'slug' => $slug,
            'status' => $creating ? 'active' : $status,
            'timezone' => $timezone,
            'language' => $language,
            'settings' => $settings,
            'sip_domain' => $sipDomain,
            'short_code' => $shortCode,
            'max_users' => $maxUsers,
            'max_extensions' => $maxExtensions,
            'max_supervisors' => $maxSupervisors,
            'max_devices' => $maxDevices,
            'max_concurrent_calls' => $maxConcurrent,
            'max_outbound_calls' => $maxOutbound,
            'voicemail_max_mb' => $voicemailMaxMb,
            'cdr_records_days' => $cdrDays,
            'recordings_days' => $recDays,
            'accept_unidentified_sip' => $acceptUnidentified,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertUniqueIdentity(array $data, ?string $ignoreId): void
    {
        $bySlug = $this->tenants->findBySlug($data['slug']);
        if ($bySlug !== null && (string) $bySlug['id'] !== (string) $ignoreId) {
            throw new ValidationException(['slug' => ['unique']]);
        }
        $byDomain = $this->tenants->findBySipDomain($data['sip_domain']);
        if ($byDomain !== null && (string) $byDomain['id'] !== (string) $ignoreId) {
            throw new ValidationException(['sip_domain' => ['unique']]);
        }
        $byCode = $this->tenants->findByShortCode($data['short_code']);
        if ($byCode !== null && (string) $byCode['id'] !== (string) $ignoreId) {
            throw new ValidationException(['short_code' => ['unique']]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertCapsNotBelowUsage(string $tenantId, array $data): void
    {
        $used = $this->usage($tenantId);
        if ($data['max_users'] < $used['users']) {
            throw new ValidationException(['max_users' => ['below_usage']]);
        }
        if ($data['max_extensions'] < $used['extensions']) {
            throw new ValidationException(['max_extensions' => ['below_usage']]);
        }
        if ($data['max_supervisors'] < $used['supervisors']) {
            throw new ValidationException(['max_supervisors' => ['below_usage']]);
        }
        if ($data['max_devices'] < $used['devices']) {
            throw new ValidationException(['max_devices' => ['below_usage']]);
        }
    }

    /**
     * @return array{users: int, extensions: int, supervisors: int, devices: int}
     */
    private function usage(string $tenantId): array
    {
        $ctx = TenantContext::forTenant($tenantId);

        return [
            'users' => count($this->factory->tenant('users_user_tenants', $ctx)->all()),
            'extensions' => count($this->factory->tenant('extensions_extensions', $ctx)->all()),
            'supervisors' => $this->supervisorUsage($ctx),
            'devices' => count($this->factory->tenant('devices_devices', $ctx)->all()),
        ];
    }

    private function supervisorUsage(TenantContext $ctx): int
    {
        try {
            $ids = [];
            foreach ($this->factory->tenant('queue_members', $ctx)->all() as $row) {
                $desk = strtolower(trim((string) ($row['desk'] ?? 'agent')));
                if ($desk === 'supervisor' || $desk === 'both') {
                    $eid = (string) ($row['extension_id'] ?? '');
                    if ($eid !== '') {
                        $ids[$eid] = true;
                    }
                }
            }

            return count($ids);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function slugFromName(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '' || preg_match('/^[a-z]/', $slug) !== 1) {
            $slug = 'org-' . $slug;
        }
        $slug = trim(substr($slug, 0, 60), '-');
        if ($slug === '' || in_array($slug, self::RESERVED_SLUGS, true)) {
            $slug = 'org';
        }

        return $slug;
    }

    private function nextShortCode(): string
    {
        $used = [];
        foreach ($this->tenants->all() as $row) {
            $code = $this->tenants->shortCodeOf($row);
            if ($code !== '') {
                $used[$code] = true;
            }
        }
        for ($i = 1; $i <= 99; $i++) {
            $code = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            if (!isset($used[$code])) {
                return $code;
            }
        }

        throw new ConflictException('No free tenant short codes remain');
    }

    private function validSipDomain(string $domain): bool
    {
        if (strlen($domain) > 190 || strlen($domain) < 3) {
            return false;
        }

        return (bool) preg_match(
            '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/',
            $domain,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalPositiveInt(array $payload, string $key, int $fallback, int $default): int
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return $fallback > 0 ? $fallback : $default;
        }
        $n = (int) $payload[$key];
        if ($n <= 0) {
            return $default;
        }

        return $n;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalNonNegativeInt(array $payload, string $key, int $fallback): int
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return max(0, $fallback);
        }
        $n = (int) $payload[$key];

        return max(0, $n);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalNullableDays(array $payload, string $key, mixed $existing): ?int
    {
        if (!array_key_exists($key, $payload)) {
            if ($existing === null || $existing === '') {
                return null;
            }

            return max(1, (int) $existing);
        }
        if ($payload[$key] === null || $payload[$key] === '') {
            return null;
        }
        $n = (int) $payload[$key];

        return $n < 1 ? null : $n;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $id = (string) $row['id'];
        $license = $this->tenants->license($id);
        $used = $this->usage($id);
        $cdr = $row['cdr_records_days'] ?? null;
        $rec = $row['recordings_days'] ?? null;
        [$timezone, $language] = $this->platformLocale();

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'status' => $row['status'],
            'timezone' => $timezone,
            'language' => $language,
            'sip_domain' => $this->tenants->sipDomainOf($row),
            'short_code' => $this->tenants->shortCodeOf($row),
            'sip_base' => TenantSip::sipBase(),
            'max_users' => $license['max_users'],
            'max_extensions' => $license['max_extensions'],
            'max_supervisors' => $license['max_supervisors'] ?? TenantSip::DEFAULT_MAX_SUPERVISORS,
            'max_devices' => $license['max_devices'],
            'max_concurrent_calls' => $license['max_concurrent_calls'],
            'max_outbound_calls' => $license['max_outbound_calls'],
            'voicemail_max_mb' => $license['voicemail_max_mb'],
            'cdr_records_days' => $cdr === null || $cdr === '' ? null : (int) $cdr,
            'recordings_days' => $rec === null || $rec === '' ? null : (int) $rec,
            'accept_unidentified_sip' => $this->asFlag($row['accept_unidentified_sip'] ?? 0),
            'users_used' => $used['users'],
            'extensions_used' => $used['extensions'],
            'supervisors_used' => $used['supervisors'],
            'devices_used' => $used['devices'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * Appliance-wide locale from Captain Bridge (settings_platform). Tenants do not have their own timezone/language.
     *
     * @return array{0: string, 1: string}
     */
    private function platformLocale(): array
    {
        $row = $this->factory->system('settings_platform')->all()[0] ?? null;
        $timezone = is_string($row['timezone'] ?? null) && $row['timezone'] !== ''
            ? (string) $row['timezone']
            : 'UTC';
        $language = is_string($row['language'] ?? null) && $row['language'] !== ''
            ? (string) $row['language']
            : 'en';
        try {
            new DateTimeZone($timezone);
        } catch (Exception) {
            $timezone = 'UTC';
        }
        if (preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $language) !== 1) {
            $language = 'en';
        }

        return [$timezone, $language];
    }

    private function asFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));

            return in_array($v, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
