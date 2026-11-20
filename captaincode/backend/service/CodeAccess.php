<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;

/**
 * Who may do what with a code, from the code's people lists:
 *  - caller   may call the code (phone list when the code is limited; portal Emergency button),
 *  - alerted  gets the live portal alert: users behind the code's extension and ring-group call-outs
 *             (the same people the phone calls),
 *  - manager  may acknowledge, clear and mark false alarm (organization admins with
 *             captaincode.respond may as well, checked by the caller of this class).
 * People are extensions or teams; users are reached through the extensions linked to them.
 */
final class CodeAccess
{
    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CodeService $codes,
    ) {
    }

    /** @return array{extensions: list<string>, numbers: list<string>, teams: list<string>} */
    public function me(TenantContext $ctx, string $userId): array
    {
        $key = $ctx->tenantId() . ':' . $userId;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $ext = [];
        try {
            foreach ($this->factory->tenant('users_user_extensions', $ctx)->where(['user_id' => $userId]) as $l) {
                $ext[] = (string) $l['extension_id'];
            }
        } catch (\Throwable) {
        }
        $numbers = [];
        $teams = [];
        foreach (array_unique($ext) as $id) {
            $row = $this->extension($ctx, $id);
            if ($row !== null) {
                $numbers[] = (string) $row['number'];
                if ((string) ($row['team_id'] ?? '') !== '') {
                    $teams[] = (string) $row['team_id'];
                }
            }
        }

        return $this->memo[$key] = ['extensions' => array_values(array_unique($ext)), 'numbers' => array_values(array_unique($numbers)), 'teams' => array_values(array_unique($teams))];
    }

    /** @param array<string, mixed> $code */
    public function canCall(TenantContext $ctx, array $code, string $userId): bool
    {
        $me = $this->me($ctx, $userId);
        if ($me['extensions'] === [] || !(bool) $code['enabled'] || !(bool) $code['live']) {
            return false;
        }

        return (string) $code['allow_mode'] === 'all' || $this->listed($ctx, (string) $code['id'], 'caller', $me);
    }

    /** @param array<string, mixed> $code */
    public function isManager(TenantContext $ctx, array $code, string $userId): bool
    {
        return $this->listed($ctx, (string) $code['id'], 'manager', $this->me($ctx, $userId));
    }

    /** @param array<string, mixed> $code */
    public function isAlerted(TenantContext $ctx, array $code, string $userId): bool
    {
        $me = $this->me($ctx, $userId);

        return array_intersect($me['extensions'], $this->alertedExtensionIds($ctx, (string) $code['id'])) !== [];
    }

    /**
     * Users to tell about a change: everyone alerted by the code and every manager.
     *
     * @return list<string>
     */
    public function recipients(TenantContext $ctx, string $codeId): array
    {
        $ext = $this->alertedExtensionIds($ctx, $codeId);
        foreach ($this->codes->people($ctx, $codeId) as $p) {
            if ((string) $p['role'] !== 'manager') {
                continue;
            }
            $ext = [...$ext, ...$this->extensionsOf($ctx, (string) $p['kind'], (string) $p['ref_id'])];
        }
        $ext = array_values(array_unique($ext));
        if ($ext === []) {
            return [];
        }
        $users = [];
        try {
            foreach (array_chunk($ext, 300) as $chunk) {
                foreach ($this->factory->tenant('users_user_extensions', $ctx)->filter([['extension_id', 'IN', $chunk]]) as $l) {
                    $users[] = (string) $l['user_id'];
                }
            }
        } catch (\Throwable) {
        }

        return array_values(array_unique($users));
    }

    /**
     * Extensions reached by the code's call-outs: extension targets and ring-group members.
     *
     * @return list<string>
     */
    public function alertedExtensionIds(TenantContext $ctx, string $codeId): array
    {
        $out = [];
        foreach ($this->codes->targets($ctx, $codeId) as $t) {
            $id = (string) ($t['target_id'] ?? '');
            if ($id === '') {
                continue;
            }
            if ((string) $t['kind'] === 'extension') {
                $out[] = $id;
            } elseif ((string) $t['kind'] === 'ringgroup') {
                try {
                    foreach ($this->factory->tenant('ringgroup_members', $ctx)->where(['ringgroup_id' => $id]) as $m) {
                        $out[] = (string) $m['extension_id'];
                    }
                } catch (\Throwable) {
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array{extensions: list<string>, numbers: list<string>, teams: list<string>} $me */
    private function listed(TenantContext $ctx, string $codeId, string $role, array $me): bool
    {
        foreach ($this->codes->people($ctx, $codeId, $role) as $p) {
            $ref = (string) $p['ref_id'];
            if (((string) $p['kind'] === 'extension' && in_array($ref, $me['extensions'], true))
                || ((string) $p['kind'] === 'team' && in_array($ref, $me['teams'], true))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function extensionsOf(TenantContext $ctx, string $kind, string $ref): array
    {
        if ($kind === 'extension') {
            return [$ref];
        }
        try {
            return array_map(static fn (array $r): string => (string) $r['id'], $this->factory->tenant('extensions_extensions', $ctx)->where(['team_id' => $ref]));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function extension(TenantContext $ctx, string $id): ?array
    {
        try {
            return $this->factory->tenant('extensions_extensions', $ctx)->find($id);
        } catch (\Throwable) {
            return null;
        }
    }
}
