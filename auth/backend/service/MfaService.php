<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Service;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\SessionSurface;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthenticationException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantSelection;
use CaptainPbx\Modules\Auth\Account\AccountRepository;
use OTPHP\TOTP;
use Symfony\Component\HttpFoundation\Request;

final class MfaService
{
    public const ISSUER = 'CaptainPBX';
    private const ALGORITHM = 'sha1';
    private const DIGITS = 6;
    private const PERIOD = 30;
    private const BACKUP_COUNT = 10;
    private const MODES = ['off', 'optional', 'required'];
    private const SURFACES = ['portal', 'admin', 'both'];

    private readonly Records $totp;
    private readonly Records $backupCodes;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly SecretBox $secrets,
        private readonly CurrentTenant $current,
        private readonly TenantSelection $tenantSelection,
        private readonly AuthSession $session,
        private readonly Clock $clock,
        private readonly UserIdentityDirectory $userIdentities,
        private readonly AccountRepository $accounts,
        private readonly AuditHook $audit,
    ) {
        $this->totp = $factory->global('auth_mfa_totp');
        $this->backupCodes = $factory->global('auth_mfa_backup_codes');
    }

    public function isEnabled(string $accountId): bool
    {
        $row = $this->totpRow($accountId);
        if ($row === null) {
            return false;
        }
        $enabledAt = $row['enabled_at'] ?? null;

        return is_string($enabledAt) && $enabledAt !== '';
    }

    /**
     * @param list<string> $identityIds
     * @return array<string, bool>
     */
    public function enrolledForIdentities(array $identityIds): array
    {
        $out = [];
        foreach ($identityIds as $id) {
            $id = (string) $id;
            if ($id !== '') {
                $out[$id] = $this->isEnabled($id);
            }
        }

        return $out;
    }

    /**
     * @return array{mode: string, surfaces: string}
     */
    public function policyForTenant(string $tenantId): array
    {
        $rows = $this->factory->tenant('auth_mfa_tenant_settings', TenantContext::forTenant($tenantId))->all();
        if ($rows === []) {
            return ['mode' => 'off', 'surfaces' => 'portal'];
        }
        $row = $rows[0];

        return [
            'mode' => $this->normalizeMode((string) ($row['mode'] ?? 'off')),
            'surfaces' => $this->normalizeSurfaces((string) ($row['surfaces'] ?? 'portal')),
        ];
    }

    public function savePolicy(string $tenantId, string $mode, string $surfaces, ?string $updatedBy = null): void
    {
        $mode = $this->normalizeMode($mode);
        $surfaces = $this->normalizeSurfaces($surfaces);
        if (!in_array($mode, self::MODES, true)) {
            throw new ValidationException(['mode' => ['invalid']]);
        }
        if (!in_array($surfaces, self::SURFACES, true)) {
            throw new ValidationException(['surfaces' => ['invalid']]);
        }
        $records = $this->factory->tenant('auth_mfa_tenant_settings', TenantContext::forTenant($tenantId));
        $rows = $records->all();
        if ($rows === []) {
            $records->insert([
                'mode' => $mode,
                'surfaces' => $surfaces,
                'updated_by' => $updatedBy,
            ]);
        } else {
            $records->update((string) $rows[0]['id'], [
                'mode' => $mode,
                'surfaces' => $surfaces,
                'updated_by' => $updatedBy,
            ]);
        }
        $this->audit->record(new AuditEvent(
            'mfa.policy.save',
            'auth_mfa_tenant_settings',
            TableKind::TENANT,
            $tenantId,
            $tenantId,
            null,
            ['mode' => $mode, 'surfaces' => $surfaces],
        ));
    }

    /**
     * @return array{otpauth_uri: string, secret: string, qr_svg: string}
     */
    public function startEnroll(string $accountId, string $username, SessionSurface $surface = SessionSurface::Portal): array
    {
        if ($surface !== SessionSurface::Portal) {
            throw new AccessDeniedException('auth.login');
        }
        if ($this->accounts->find($accountId) === null) {
            throw new AuthenticationException('Authentication required');
        }
        if ($this->isEnabled($accountId)) {
            throw new ValidationException(['mfa' => ['already_enabled']]);
        }
        $totp = TOTP::create(null, self::PERIOD, self::ALGORITHM, self::DIGITS);
        $totp->setLabel($username !== '' ? $username : $accountId);
        $totp->setIssuer(self::ISSUER);
        $secret = $totp->getSecret();
        $cipher = $this->secrets->encrypt($secret);
        $existing = $this->totpRow($accountId);
        if ($existing === null) {
            $this->totp->insert([
                'auth_account_id' => $accountId,
                'secret_ciphertext' => '',
                'enabled_at' => null,
                'algorithm' => self::ALGORITHM,
                'digits' => self::DIGITS,
                'period' => self::PERIOD,
                'last_mfa_login_at' => null,
                'pending_secret_ciphertext' => $cipher,
            ]);
        } else {
            $this->totp->update((string) $existing['id'], [
                'pending_secret_ciphertext' => $cipher,
                'algorithm' => self::ALGORITHM,
                'digits' => self::DIGITS,
                'period' => self::PERIOD,
            ]);
        }
        $uri = $totp->getProvisioningUri();
        $this->audit->record(new AuditEvent(
            'mfa.enroll.start',
            'auth_mfa_totp',
            TableKind::GLOBAL,
            $accountId,
            null,
            null,
            ['username' => strtolower($username)],
        ));

        return [
            'otpauth_uri' => $uri,
            'secret' => $secret,
            'qr_svg' => $this->generateQrSvg($uri),
        ];
    }

    /**
     * @return list<string> plaintext backup codes (once)
     */
    public function confirmEnroll(string $accountId, string $code, SessionSurface $surface = SessionSurface::Portal): array
    {
        if ($surface !== SessionSurface::Portal) {
            throw new AccessDeniedException('auth.login');
        }
        $row = $this->totpRow($accountId);
        $pending = is_array($row) ? ($row['pending_secret_ciphertext'] ?? null) : null;
        if (!is_string($pending) || $pending === '') {
            throw new ValidationException(['code' => ['enroll_not_started']]);
        }
        $secret = $this->secrets->decrypt($pending);
        if (!$this->verifyTotpSecret($secret, $code, $row)) {
            $this->audit->record(new AuditEvent(
                'mfa.enroll.fail',
                'auth_mfa_totp',
                TableKind::GLOBAL,
                $accountId,
                null,
                null,
                ['reason' => 'bad_code'],
            ));
            throw new AuthenticationException('Invalid credentials');
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $this->totp->update((string) $row['id'], [
            'secret_ciphertext' => $pending,
            'pending_secret_ciphertext' => null,
            'enabled_at' => $now,
            'algorithm' => self::ALGORITHM,
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ]);
        $this->wipeBackupCodes($accountId);
        $codes = $this->mintBackupCodes($accountId);
        $this->audit->record(new AuditEvent(
            'mfa.enroll.confirm',
            'auth_mfa_totp',
            TableKind::GLOBAL,
            $accountId,
            null,
            null,
            null,
        ));

        return $codes;
    }

    public function verify(string $accountId, string $code): void
    {
        if (!$this->isEnabled($accountId)) {
            throw new ValidationException(['mfa' => ['not_enabled']]);
        }
        $row = $this->totpRow($accountId);
        if ($row === null) {
            throw new ValidationException(['mfa' => ['not_enabled']]);
        }
        $code = trim($code);
        $ok = false;
        if (preg_match('/^\d{6}$/', $code) === 1) {
            $secret = $this->secrets->decrypt((string) $row['secret_ciphertext']);
            $ok = $this->verifyTotpSecret($secret, $code, $row);
        }
        if (!$ok) {
            $ok = $this->consumeBackupCode($accountId, $code);
        }
        if (!$ok) {
            $this->audit->record(new AuditEvent(
                'mfa.verify.fail',
                'auth_mfa_totp',
                TableKind::GLOBAL,
                $accountId,
                null,
                null,
                null,
            ));
            throw new AuthenticationException('Invalid credentials');
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $this->totp->update((string) $row['id'], [
            'last_mfa_login_at' => $now,
            'pending_secret_ciphertext' => null,
        ]);
        $this->session->setMfaState(AuthSession::MFA_OK);
        $this->audit->record(new AuditEvent(
            'mfa.verify.ok',
            'auth_mfa_totp',
            TableKind::GLOBAL,
            $accountId,
            null,
            null,
            null,
        ));
    }

    public function reset(string $accountId): void
    {
        $row = $this->totpRow($accountId);
        if ($row !== null) {
            $this->totp->delete((string) $row['id']);
        }
        $this->wipeBackupCodes($accountId);
        $this->audit->record(new AuditEvent(
            'mfa.reset',
            'auth_mfa_totp',
            TableKind::GLOBAL,
            $accountId,
            null,
            null,
            null,
        ));
    }

    /**
     * @return array{enabled: bool, last_mfa_login_at: ?string}
     */
    public function status(string $accountId): array
    {
        $row = $this->totpRow($accountId);
        $last = null;
        if ($row !== null && isset($row['last_mfa_login_at']) && is_string($row['last_mfa_login_at']) && $row['last_mfa_login_at'] !== '') {
            $last = $row['last_mfa_login_at'];
        }

        return [
            'enabled' => $this->isEnabled($accountId),
            'last_mfa_login_at' => $last,
        ];
    }

    /**
     * @return list<string>
     */
    public function regenerateBackupCodes(string $accountId, string $code): array
    {
        if ($this->session->mfaState() !== AuthSession::MFA_OK) {
            throw new AuthenticationException('mfa_required');
        }
        $this->verify($accountId, $code);
        $this->wipeBackupCodes($accountId);
        $codes = $this->mintBackupCodes($accountId);
        $this->audit->record(new AuditEvent(
            'mfa.backup.regenerate',
            'auth_mfa_backup_codes',
            TableKind::GLOBAL,
            $accountId,
            null,
            null,
            null,
        ));

        return $codes;
    }

    public function generateQrSvg(string $otpauthUri): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(220, 1),
            new SvgImageBackEnd(),
        );
        $writer = new Writer($renderer);

        return $writer->writeString($otpauthUri);
    }

    public function applyPostPasswordLogin(Request $request, string $accountId): void
    {
        $identity = $this->session->identity();
        $isPlatformAdmin = $identity?->isPlatformAdmin === true;

        // Platform admins cannot sign in to the portal, so they never enroll there.
        if ($isPlatformAdmin) {
            $this->session->setMfaState($this->isEnabled($accountId) ? AuthSession::MFA_PENDING : AuthSession::MFA_OK);

            return;
        }

        if ($this->isEnabled($accountId)) {
            $this->session->setMfaState(AuthSession::MFA_PENDING);

            return;
        }

        $tenantId = $this->tenantSelection->selectedId()
            ?? $this->current->context()->tenantIdOrNull();
        if ($tenantId !== null && $this->policyForTenant($tenantId)['mode'] === 'required') {
            $this->session->setMfaState(AuthSession::MFA_ENROLL);

            return;
        }

        $this->session->setMfaState(AuthSession::MFA_OK);
    }

    public function accountIdForSessionUser(string $userId): string
    {
        return $this->userIdentities->identityIdForUser($userId) ?? $userId;
    }

    private function surfaceMatches(SessionSurface $surface, string $surfaces): bool
    {
        return match ($surfaces) {
            'both' => true,
            'portal' => $surface === SessionSurface::Portal,
            'admin' => $surface === SessionSurface::Admin,
            default => $surface === SessionSurface::Portal,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function totpRow(string $accountId): ?array
    {
        $rows = $this->totp->where(['auth_account_id' => $accountId]);

        return $rows[0] ?? null;
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function verifyTotpSecret(string $secret, string $code, ?array $row): bool
    {
        $period = is_array($row) ? (int) ($row['period'] ?? self::PERIOD) : self::PERIOD;
        $digits = is_array($row) ? (int) ($row['digits'] ?? self::DIGITS) : self::DIGITS;
        $algo = is_array($row) ? (string) ($row['algorithm'] ?? self::ALGORITHM) : self::ALGORITHM;
        $totp = TOTP::create($secret, $period, $algo, $digits);

        return $totp->verify(trim($code), null, 1);
    }

    private function wipeBackupCodes(string $accountId): void
    {
        foreach ($this->backupCodes->where(['auth_account_id' => $accountId]) as $row) {
            $this->backupCodes->delete((string) $row['id']);
        }
    }

    /**
     * @return list<string>
     */
    private function mintBackupCodes(string $accountId): array
    {
        $plain = [];
        for ($i = 0; $i < self::BACKUP_COUNT; $i++) {
            $code = strtoupper(bin2hex(random_bytes(4)));
            $plain[] = $code;
            $hash = password_hash($code, PASSWORD_DEFAULT);
            if ($hash === false) {
                throw new \RuntimeException('Backup code hash failed');
            }
            $this->backupCodes->insert([
                'auth_account_id' => $accountId,
                'code_hash' => $hash,
                'used_at' => null,
            ]);
        }

        return $plain;
    }

    private function consumeBackupCode(string $accountId, string $code): bool
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return false;
        }
        foreach ($this->backupCodes->where(['auth_account_id' => $accountId]) as $row) {
            $used = $row['used_at'] ?? null;
            if (is_string($used) && $used !== '') {
                continue;
            }
            if (!password_verify($code, (string) $row['code_hash'])) {
                continue;
            }
            $this->backupCodes->update((string) $row['id'], [
                'used_at' => $this->clock->now()->format('Y-m-d H:i:s.u'),
            ]);

            return true;
        }

        return false;
    }

    private function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    private function normalizeSurfaces(string $surfaces): string
    {
        $surfaces = strtolower(trim($surfaces));

        return in_array($surfaces, self::SURFACES, true) ? $surfaces : 'portal';
    }
}
