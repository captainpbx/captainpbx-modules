<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Tests;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Importing\ImportRefs;
use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\Extensions\Importing\ExtensionImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonExtensionLinkImportTarget;
use CaptainPbx\Modules\Users\Importing\PersonImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class PersonExtensionLinkImportTargetTest extends ImportTargetHttpContractTestCase
{
    private string $userA = '';

    private string $userB = '';

    private string $extA = '';

    private string $extB = '';

    protected function prepare(TenantContext $a, TenantContext $b): void
    {
        $people = static::getContainer()->get(PersonImportTarget::class);
        $ext = static::getContainer()->get(ExtensionImportTarget::class);
        $this->userA = $people->upsert($a, [
            'username' => 'imp.link.a',
            'display_name' => 'Link A',
            'password' => 'link-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->userB = $people->upsert($b, [
            'username' => 'imp.link.b',
            'display_name' => 'Link B',
            'password' => 'link-password',
            'role' => 'tenant_user',
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extA = $ext->upsert($a, [
            'number' => '3931',
            'display_name' => 'Link Desk A',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
        $this->extB = $ext->upsert($b, [
            'number' => '3932',
            'display_name' => 'Link Desk B',
            'create_device' => false,
            'create_user' => false,
        ], ImportMode::CreateOnly, new ImportRefs())->id;
    }

    protected function target(): ImportTarget
    {
        return static::getContainer()->get(PersonExtensionLinkImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return ['user_id' => $this->userA, 'extension_id' => $this->extA, 'relation' => 'owner'];
    }

    protected function otherTenantRecord(): array
    {
        return ['user_id' => $this->userB, 'extension_id' => $this->extB, 'relation' => 'owner'];
    }
}
