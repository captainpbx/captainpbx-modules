<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Tests\Support\ApiTestCase;

/**
 * A platform admin uploads a backup to the inbox, names the organization (suggested from the backup),
 * and the import then runs inside that new organization without the usual caps.
 */
final class PlatformImportOrganizationTest extends ApiTestCase
{
    private ?string $dataDir = null;

    private mixed $prevDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installModule('captainimport');
        $this->prevDataDir = getenv('CAPTAIN_DATADIR');
        $this->dataDir = sys_get_temp_dir() . '/ci-import-org-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir, 0700, true);
        putenv('CAPTAIN_DATADIR=' . $this->dataDir);
        $_ENV['CAPTAIN_DATADIR'] = $this->dataDir;
    }

    protected function tearDown(): void
    {
        if (is_string($this->prevDataDir) && $this->prevDataDir !== '') {
            putenv('CAPTAIN_DATADIR=' . $this->prevDataDir);
            $_ENV['CAPTAIN_DATADIR'] = $this->prevDataDir;
        } else {
            putenv('CAPTAIN_DATADIR');
            unset($_ENV['CAPTAIN_DATADIR']);
        }
        if ($this->dataDir !== null && is_dir($this->dataDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dataDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->dataDir);
        }
        parent::tearDown();
    }

    public function testPlatformAdminCreatesTheOrganizationFromTheBackupName(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());

        $bytes = $this->archive([
            'metadata.json' => '{"date":1,"version":"17.0.28"}',
            'modulejson/Core.json' => '{"module":"core","configs":{}}',
            'modulejson/Framework.json' => '{"module":"framework","configs":{"settings":{"LEGACY_SYSTEM_IDENT":"Harbour Office"}}}',
        ]);
        [$file, $suggested, $csrf] = $this->uploadToInbox('harbour.tar', $bytes, $csrf);
        self::assertSame('harbour.tar', $file);
        self::assertSame('Harbour Office', $suggested);

        $box = $this->api('GET', '/api/v1/captainimport/inbox');
        self::assertResponseIsSuccessful();
        $row = array_values(array_filter($box['files'], static fn (array $f): bool => $f['name'] === 'harbour.tar'))[0] ?? null;
        self::assertIsArray($row);
        self::assertSame(strlen($bytes), $row['bytes']);
        self::assertNotNull($row['added']);
        self::assertNull($row['taken']);
        self::assertNull($row['version']);

        $named = $this->api('GET', '/api/v1/captainimport/inbox/name?file=' . rawurlencode($file));
        self::assertResponseIsSuccessful();
        self::assertSame('Harbour Office', $named['name'] ?? null);

        $this->api('POST', '/api/v1/captainimport/organizations', ['name' => '  ', 'file' => $file], [], $csrf);
        self::assertResponseStatusCodeSame(422);

        $opened = $this->api('POST', '/api/v1/captainimport/organizations', ['name' => 'Harbour Office East', 'file' => $file], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $opened['csrf'];
        $orgId = (string) ($opened['organization']['id'] ?? '');
        self::assertNotSame('', $orgId);
        self::assertSame('Harbour Office East', $opened['organization']['name'] ?? null);
        self::assertSame('harbour-office-east', $opened['organization']['slug'] ?? null);
        $jobId = (string) ($opened['job']['id'] ?? '');
        self::assertNotSame('', $jobId);

        $license = static::getContainer()->get(TenantLookup::class)->license($orgId);
        self::assertGreaterThanOrEqual(100000, (int) $license['max_users']);
        self::assertGreaterThanOrEqual(100000, (int) $license['max_extensions']);
        self::assertGreaterThanOrEqual(100000, (int) $license['max_devices']);

        // Still in the system view: the job is listed and readable without selecting the organization.
        $list = $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertResponseIsSuccessful();
        self::assertContains($jobId, array_map(static fn (array $j): string => (string) $j['id'], $list['jobs'] ?? []));
        $got = $this->api('GET', '/api/v1/captainimport/jobs/' . $jobId);
        self::assertResponseIsSuccessful();
        self::assertSame($jobId, $got['job']['id'] ?? null);

        // An admin who has another organization selected still sees and opens this import.
        $other = $this->api('POST', '/api/v1/tenants', ['name' => 'Selected Elsewhere', 'slug' => 'selected-elsewhere'], [], $csrf);
        $csrf = (string) $other['csrf'];
        $selected = $this->api('POST', '/api/v1/tenants/select', ['tenant_id' => (string) $other['tenant']['id']], [], $csrf);
        $csrf = (string) $selected['csrf'];
        $list = $this->api('GET', '/api/v1/captainimport/jobs');
        self::assertResponseIsSuccessful();
        self::assertContains($jobId, array_map(static fn (array $j): string => (string) $j['id'], $list['jobs'] ?? []));
        $got = $this->api('GET', '/api/v1/captainimport/jobs/' . $jobId);
        self::assertResponseIsSuccessful();
        self::assertSame($jobId, $got['job']['id'] ?? null);

        self::assertFalse($opened['organization']['reused'] ?? true);

        // The screen is told when the name already belongs to an organization, ignoring case and spaces.
        $lookup = $this->api('GET', '/api/v1/captainimport/organizations/lookup?name=' . rawurlencode('  harbour   OFFICE east '));
        self::assertResponseIsSuccessful();
        self::assertSame($orgId, $lookup['existing']['id'] ?? null);
        self::assertNull($this->api('GET', '/api/v1/captainimport/organizations/lookup?name=Nobody%20Here')['existing']);

        // While its import is still open, the organization cannot get a second one.
        [$file2, $suggested2, $csrf] = $this->uploadToInbox('harbour-2.tar', $bytes, $csrf);
        self::assertSame('Harbour Office', $suggested2);
        $this->api('POST', '/api/v1/captainimport/organizations', ['name' => 'Harbour Office East', 'file' => $file2], [], $csrf);
        self::assertResponseStatusCodeSame(409);
        $csrf = $this->csrfToken();

        // Start over keeps the organization: the next import with the same name goes into it, no copy is made.
        $tenantsBefore = count($this->api('GET', '/api/v1/tenants')['tenants'] ?? []);
        $reset = $this->api('POST', '/api/v1/captainimport/jobs/' . $jobId . '/reset', [], [], $csrf);
        self::assertResponseIsSuccessful();
        $csrf = (string) ($reset['csrf'] ?? $this->csrfToken());
        $again = $this->api('POST', '/api/v1/captainimport/organizations', ['name' => 'harbour office east', 'file' => $file2], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($orgId, $again['organization']['id'] ?? null);
        self::assertTrue($again['organization']['reused'] ?? false);
        self::assertNotSame($jobId, $again['job']['id'] ?? null);
        self::assertSame($tenantsBefore, count($this->api('GET', '/api/v1/tenants')['tenants'] ?? []));
    }

    public function testOrganizationUsersCannotCreateImportOrganizations(): void
    {
        $this->createPlatformAdmin();
        $login = $this->login('admin', 'correct-horse-battery');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $tenant = $this->api('POST', '/api/v1/tenants', ['name' => 'Plain Org', 'slug' => 'plain-org'], [], $csrf);
        $csrf = (string) $tenant['csrf'];
        $tenantId = (string) $tenant['tenant']['id'];
        $this->api('POST', '/api/v1/users', [
            'username' => 'orgadmin',
            'password' => 'orgadmin-password',
            'display_name' => 'Org Admin',
            'role' => 'tenant_admin',
            'tenant_id' => $tenantId,
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'];
        $this->api('POST', '/api/v1/auth/logout', [], [], $csrf);

        $login = $this->login('orgadmin', 'orgadmin-password');
        $csrf = (string) ($login['csrf'] ?? $this->csrfToken());
        $this->api('POST', '/api/v1/captainimport/inbox/uploads', ['filename' => 'x.tar', 'size' => 10], [], $csrf);
        self::assertResponseStatusCodeSame(403);
        $this->api('POST', '/api/v1/captainimport/organizations', ['name' => 'Sneaky', 'file' => 'x.tar'], [], $csrf);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function uploadToInbox(string $filename, string $bytes, string $csrf): array
    {
        $started = $this->api('POST', '/api/v1/captainimport/inbox/uploads', [
            'filename' => $filename,
            'size' => strlen($bytes),
            'chunk_size' => max(64, strlen($bytes)),
        ], [], $csrf);
        self::assertResponseStatusCodeSame(201);
        $csrf = (string) $started['csrf'];
        $uploadId = (string) $started['upload']['id'];
        $this->client->request(
            'PUT',
            '/api/v1/captainimport/inbox/uploads/' . $uploadId . '/chunks/0',
            [],
            [],
            [
                'HTTP_X_CSRF_TOKEN' => $csrf,
                'HTTP_X_CHUNK_SHA256' => hash('sha256', $bytes),
                'CONTENT_TYPE' => 'application/octet-stream',
            ],
            $bytes,
        );
        self::assertResponseIsSuccessful();
        $csrf = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['csrf'] ?? $csrf);
        $done = $this->api('POST', '/api/v1/captainimport/inbox/uploads/' . $uploadId . '/complete', [], [], $csrf);
        self::assertResponseIsSuccessful();

        return [(string) $done['file'], (string) $done['name'], (string) $done['csrf']];
    }

    /**
     * @param array<string, string> $files
     */
    private function archive(array $files): string
    {
        $out = '';
        foreach ($files as $name => $body) {
            $h = str_repeat("\0", 512);
            for ($i = 0, $n = strlen($name); $i < $n && $i < 100; $i++) {
                $h[$i] = $name[$i];
            }
            $h[100] = '0';
            $size = str_pad(decoct(strlen($body)), 11, '0', STR_PAD_LEFT) . "\0";
            for ($i = 0; $i < 12; $i++) {
                $h[124 + $i] = $size[$i];
            }
            $h[156] = '0';
            for ($i = 0; $i < 5; $i++) {
                $h[257 + $i] = 'ustar'[$i];
            }
            $sum = 0;
            for ($i = 0; $i < 512; $i++) {
                $sum += ($i >= 148 && $i < 156) ? 32 : ord($h[$i]);
            }
            $chk = str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ";
            for ($i = 0; $i < 8; $i++) {
                $h[148 + $i] = $chk[$i];
            }
            $out .= $h . $body . str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        }

        return $out . str_repeat("\0", 1024);
    }
}
