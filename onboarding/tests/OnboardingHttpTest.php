<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Onboarding\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\Modules\Auth\Service\AuthService;
use CaptainPbx\Tests\Support\ApiTestCase;

final class OnboardingHttpTest extends ApiTestCase
{
    private string $dataDir = '';

    private ?string $previousDataDir = null;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('CAPTAIN_DATADIR') ?: null;
        $this->dataDir = sys_get_temp_dir() . '/captain-onboarding-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir . '/captainshield/desired', 0777, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;

        parent::setUp();
        static::getContainer()->get(AuthService::class)->createPlatformAdmin(
            'captain',
            'captain@example.com',
            'Ayeayecaptain',
        );
    }

    protected function tearDown(): void
    {
        if ($this->previousDataDir !== null && $this->previousDataDir !== '') {
            putenv('CAPTAIN_DATADIR=' . $this->previousDataDir);
            $_ENV['CAPTAIN_DATADIR'] = $this->previousDataDir;
        } else {
            putenv('CAPTAIN_DATADIR');
            unset($_ENV['CAPTAIN_DATADIR']);
        }
        if ($this->dataDir !== '' && is_dir($this->dataDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dataDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->dataDir);
        }
        parent::tearDown();
    }

    public function testWizardReplaceAdminTenantRemindCompleteRestart(): void
    {
        $login = $this->login('captain', 'Ayeayecaptain');
        self::assertResponseIsSuccessful();
        $csrf = (string) $login['csrf'];

        $license = $this->api('GET', '/api/v1/onboarding/license');
        self::assertResponseIsSuccessful();
        self::assertNotSame('', $license['text'] ?? '');
        $accepted = $this->api('POST', '/api/v1/onboarding/license', [
            'accepted' => true,
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($accepted['onboarding']['steps']['license']['done']);
        $csrf = (string) $accepted['csrf'];

        $locale = $this->api('POST', '/api/v1/onboarding/locale', [
            'language' => 'en',
            'timezone' => 'UTC',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($locale['onboarding']['steps']['locale']['done']);
        $csrf = (string) $locale['csrf'];

        $status = $this->api('GET', '/api/v1/onboarding/status');
        self::assertResponseIsSuccessful();
        self::assertTrue($status['onboarding']['required']);
        self::assertFalse($status['onboarding']['steps']['admin']['done']);
        self::assertTrue($status['onboarding']['steps']['admin']['current_is_seed']);
        self::assertSame('captain', $status['onboarding']['seed_username']);
        self::assertContains('127.0.0.1', $status['onboarding']['admin_allow']);
        self::assertTrue($status['onboarding']['steps']['shield']['setup_needed']);
        self::assertFalse($status['onboarding']['steps']['shield']['done']);

        $replaced = $this->api('POST', '/api/v1/onboarding/replace-admin', [
            'username' => 'opsadmin',
            'email' => 'ops@example.com',
            'password' => 'correct-horse-battery',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('opsadmin', $replaced['user']['username']);
        self::assertTrue($replaced['onboarding']['steps']['admin']['done']);
        self::assertFalse($replaced['onboarding']['steps']['admin']['current_is_seed']);
        $csrf = (string) $replaced['csrf'];

        $this->login('captain', 'Ayeayecaptain');
        self::assertResponseStatusCodeSame(401);

        $login = $this->login('opsadmin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = (string) $login['csrf'];

        $reminded = $this->api('POST', '/api/v1/onboarding/remind-shield', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($reminded['onboarding']['steps']['shield']['reminded']);
        $setupNeeded = (bool) $reminded['onboarding']['steps']['shield']['setup_needed'];
        self::assertSame($setupNeeded, $reminded['onboarding']['firewall_nag']);
        // Wizard stays required until POST complete.
        self::assertTrue($reminded['onboarding']['required']);
        $csrf = (string) $reminded['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Acme',
            'slug' => 'acme',
            'sip_domain' => 'acme.local',
            'short_code' => '10',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertIsArray($tenant['tenant'] ?? null);
        self::assertIsString($tenant['tenant']['id'] ?? null);
        $csrf = (string) $tenant['csrf'];

        $selected = $this->api('POST', '/api/v1/tenants/select', [
            'tenant_id' => $tenant['tenant']['id'],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame('tenant', $selected['scope'] ?? null);
        $csrf = (string) $selected['csrf'];

        $done = $this->api('POST', '/api/v1/onboarding/complete', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($done['onboarding']['completed']);
        self::assertFalse($done['onboarding']['required']);
        self::assertTrue($done['require_login']);
        self::assertSame('opsadmin', $done['login_username']);

        $this->api('GET', '/api/v1/tenants/context');
        self::assertResponseStatusCodeSame(401);

        $login = $this->login('opsadmin', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = (string) $login['csrf'];

        $ctx = $this->api('GET', '/api/v1/tenants/context');
        self::assertResponseIsSuccessful();
        self::assertSame('system', $ctx['scope'] ?? null);
        self::assertNull($ctx['tenant'] ?? null);

        // A newer license sends a finished appliance back to the license step only.
        $state = static::getContainer()->get(RecordsFactory::class)->global('onboarding_state');
        $row = $state->all()[0];
        $state->update((string) $row['id'], ['license_version' => '1']);
        $stale = $this->api('GET', '/api/v1/onboarding/status');
        self::assertResponseIsSuccessful();
        self::assertTrue($stale['onboarding']['required']);
        self::assertFalse($stale['onboarding']['steps']['license']['done']);
        self::assertTrue($stale['onboarding']['steps']['license']['reaccept']);
        self::assertSame('1', $stale['onboarding']['steps']['license']['accepted_version']);

        $reaccepted = $this->api('POST', '/api/v1/onboarding/license', ['accepted' => true], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($reaccepted['onboarding']['required']);
        self::assertTrue($reaccepted['onboarding']['steps']['license']['done']);
        self::assertFalse($reaccepted['onboarding']['steps']['license']['reaccept']);
        self::assertSame('opsadmin', $state->all()[0]['license_accepted_by'] ?? null);
        $csrf = (string) $reaccepted['csrf'];

        $restarted = $this->api('POST', '/api/v1/onboarding/restart', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($restarted['onboarding']['completed']);
        self::assertFalse($restarted['onboarding']['steps']['shield']['reminded']);
        self::assertFalse($restarted['onboarding']['steps']['locale']['done']);
        self::assertTrue($restarted['onboarding']['steps']['admin']['done']);
        self::assertTrue($restarted['onboarding']['steps']['tenant']['done']);
        self::assertTrue($restarted['onboarding']['required']);
    }

    public function testRejectsSeedUsernameOnReplaceAdmin(): void
    {
        $login = $this->login('captain', 'Ayeayecaptain');
        $csrf = (string) $login['csrf'];
        $this->api('POST', '/api/v1/onboarding/replace-admin', [
            'username' => 'captain',
            'email' => 'other@example.com',
            'password' => 'correct-horse-battery',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);
    }

    public function testCompleteBlockedWhileSeedActive(): void
    {
        $login = $this->login('captain', 'Ayeayecaptain');
        $csrf = (string) $login['csrf'];

        $status = $this->api('GET', '/api/v1/onboarding/status');
        self::assertResponseIsSuccessful();
        self::assertTrue($status['onboarding']['required']);
        self::assertFalse($status['onboarding']['steps']['admin']['done']);
        self::assertTrue($status['onboarding']['steps']['admin']['current_is_seed']);

        $this->api('POST', '/api/v1/onboarding/complete', [], [], $csrf);
        self::assertResponseStatusCodeSame(409);
    }

    public function testCompleteBlockedUntilLicenseAccepted(): void
    {
        $login = $this->login('captain', 'Ayeayecaptain');
        $csrf = (string) $login['csrf'];

        $replaced = $this->api('POST', '/api/v1/onboarding/replace-admin', [
            'username' => 'opsadmin3',
            'email' => 'ops3@example.com',
            'password' => 'correct-horse-battery',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $replaced['csrf'];

        $login = $this->login('opsadmin3', 'correct-horse-battery');
        self::assertResponseIsSuccessful();
        $csrf = (string) $login['csrf'];

        $reminded = $this->api('POST', '/api/v1/onboarding/remind-shield', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $reminded['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Acme3',
            'slug' => 'acme3',
            'sip_domain' => 'acme3.local',
            'short_code' => '12',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $tenant['csrf'];

        $this->api('POST', '/api/v1/onboarding/complete', [], [], $csrf);
        self::assertResponseStatusCodeSame(409);

        $accepted = $this->api('POST', '/api/v1/onboarding/license', ['accepted' => true], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $accepted['csrf'];

        $done = $this->api('POST', '/api/v1/onboarding/complete', [], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($done['onboarding']['completed']);
    }

    public function testShieldSetupRequiresCountries(): void
    {
        $login = $this->login('captain', 'Ayeayecaptain');
        $csrf = (string) $login['csrf'];

        $replaced = $this->api('POST', '/api/v1/onboarding/replace-admin', [
            'username' => 'opsadmin2',
            'email' => 'ops2@example.com',
            'password' => 'correct-horse-battery',
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) $replaced['csrf'];

        $tenant = $this->api('POST', '/api/v1/tenants', [
            'name' => 'Acme2',
            'slug' => 'acme2',
            'sip_domain' => 'acme2.local',
            'short_code' => '11',
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $tenant['csrf'];

        $this->api('POST', '/api/v1/onboarding/shield-setup', [
            'admin_ips' => ['127.0.0.1'],
            'countries' => [],
        ], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $applied = $this->api('POST', '/api/v1/onboarding/shield-setup', [
            'admin_ips' => [],
            'countries' => ['US'],
        ], [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertFalse($applied['onboarding']['steps']['shield']['setup_needed']);
        self::assertTrue($applied['onboarding']['steps']['shield']['done']);
        self::assertContains('127.0.0.1', $applied['onboarding']['admin_allow']);
    }
}
