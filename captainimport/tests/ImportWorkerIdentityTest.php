<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\TenantWork;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\Modules\CaptainImport\Service\ImportWorkerAuth;
use CaptainPbx\Modules\Groups\Importing\TeamImportTarget;
use CaptainPbx\Tests\Support\ApiTestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class ImportWorkerIdentityTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
    }

    public function testUpsertFromJobHandlerWithoutHttpSession(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Import Worker', 'slug' => 'imp-worker'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => $tenantId], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $created = $this->api('POST', '/api/v1/captainimport/jobs', [], [], $csrf);
        $csrf = (string) $created['csrf'];
        $jobId = (string) $created['job']['id'];
        $approved = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/steps/teams/approve', [], [], $csrf);
        self::assertResponseIsSuccessful();
        unset($approved);

        $stack = static::getContainer()->get(RequestStack::class);
        while ($stack->getCurrentRequest() !== null) {
            $stack->pop();
        }
        self::assertNull($stack->getCurrentRequest());

        $auth = static::getContainer()->get(ImportWorkerAuth::class);
        $ctx = $auth->bindApproved(TenantContext::forTenant($tenantId), $jobId, 'teams');
        self::assertSame($tenantId, $ctx->tenantId());
        $session = static::getContainer()->get(AuthSession::class);
        self::assertNotNull($session->identity());

        $target = static::getContainer()->get(TeamImportTarget::class);
        $out = $target->upsert($ctx, ['name' => 'Worker Team'], ImportMode::CreateOnly, new ImportRefs());
        self::assertNotSame('', $out->id);
        self::assertNotNull($target->findExisting($ctx, 'name:worker team'));
    }

    public function testTenantWorkRejectsNonImportingCaller(): void
    {
        $this->expectException(\LogicException::class);
        static::getContainer()->get(TenantWork::class)->run(
            TenantContext::forTenant('t1'),
            static fn (): bool => true,
        );
    }
}
