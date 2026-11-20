<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainCode\Config\CodeDialplan;

/**
 * Actions started from the web: activate, repeat the announcement, retry one target, stop and all
 * clear. Each one runs the same generated dialplan as a code dialed from a phone. Nothing here touches
 * calls that are not part of the incident.
 */
final class CodeTelephony
{
    public function __construct(
        private readonly AmiClient $ami,
        private readonly TenantLookup $tenants,
    ) {
    }

    /** New activation id (digits only, like the one the dialplan makes from UNIQUEID). */
    public static function newUid(): string
    {
        return (string) (int) (microtime(true) * 1000) . (string) random_int(100, 999);
    }

    public function activate(TenantContext $ctx, string $codeId, string $uid, string $location, string $user, bool $test, string $method): bool
    {
        return $this->api($ctx, 'web', [
            '__CC_CODE' => $codeId,
            '__CC_UID' => $uid,
            '__CC_LOC' => preg_replace('/\D/', '', $location) ?? '',
            '__CC_USER' => substr(preg_replace('/[^A-Za-z0-9._@-]/', '', $user) ?? '', 0, 64),
            '__CC_TEST' => $test ? '1' : '0',
            '__CC_METHOD' => in_array($method, ['api', 'portal'], true) ? $method : 'web',
        ]);
    }

    public function repeat(TenantContext $ctx, string $codeId, string $uid, string $location): bool
    {
        return $this->api($ctx, 'repeat', ['__CC_CODE' => $codeId, '__CC_UID' => $uid, '__CC_LOC' => preg_replace('/\D/', '', $location) ?? '']);
    }

    public function retry(TenantContext $ctx, string $codeId, string $uid, string $location, string $ref): bool
    {
        if (preg_match('/^[pc][0-9]{1,3}$/', $ref) !== 1) {
            return false;
        }
        $this->ami->databaseDel('CCS/' . $this->slug($ctx), $uid);

        return $this->api($ctx, 'retry', ['__CC_CODE' => $codeId, '__CC_UID' => $uid, '__CC_LOC' => preg_replace('/\D/', '', $location) ?? '', '__CC_REF' => $ref]);
    }

    /** Stops announcement repeats and pending call-out retries; frees the code for a new incident. */
    public function stop(TenantContext $ctx, string $codeId, string $uid): void
    {
        $slug = $this->slug($ctx);
        $this->ami->databasePut('CCS/' . $slug, $uid, '1');
        foreach ($this->ami->databaseTree('CCA/' . $slug) as $key => $value) {
            if ($key === $codeId && str_ends_with((string) $value, '-' . $uid)) {
                $this->ami->databaseDel('CCA/' . $slug, $codeId);
            }
        }
    }

    public function allClear(TenantContext $ctx, string $codeId, string $uid, string $location): bool
    {
        return $this->api($ctx, 'allclear', ['__CC_CODE' => $codeId, '__CC_UID' => $uid, '__CC_LOC' => preg_replace('/\D/', '', $location) ?? '']);
    }

    /** @return array<string, string> uid => journal line */
    public function activationJournal(TenantContext $ctx): array
    {
        return $this->ami->databaseTree('CC/' . $this->slug($ctx));
    }

    /** @return array<string, string> response id => journal line */
    public function responseJournal(TenantContext $ctx): array
    {
        return $this->ami->databaseTree('CCR/' . $this->slug($ctx));
    }

    public function forgetActivation(TenantContext $ctx, string $uid): void
    {
        $this->ami->databaseDel('CC/' . $this->slug($ctx), $uid);
    }

    public function forgetResponse(TenantContext $ctx, string $rid): void
    {
        $this->ami->databaseDel('CCR/' . $this->slug($ctx), $rid);
    }

    /** @param array<string, string> $vars */
    private function api(TenantContext $ctx, string $exten, array $vars): bool
    {
        $slug = $this->slug($ctx);

        return $this->ami->originateDialplan([
            'channel' => 'Local/' . $exten . '@' . CodeDialplan::context($slug, 'api'),
            'context' => CodeDialplan::context($slug, 'sink'),
            'exten' => 's',
            'priority' => '1',
            'timeout' => 30000,
            'account' => (string) $ctx->tenantId(),
            'callerid' => '"Captain Code" <0>',
            'variables' => $vars,
        ]);
    }

    private function slug(TenantContext $ctx): string
    {
        return (string) $this->tenants->slug((string) $ctx->tenantId());
    }
}
