<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Blueprint;
use CaptainPbx\CaptainCore\Database\Schema\Schema;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Ulid;

return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'auth';
    }

    public function version(): string
    {
        return '007';
    }

    public function description(): string
    {
        return 'tenant_scoped_usernames';
    }

    /**
     * @return list<string>
     */
    public function ownedTables(): array
    {
        return ['auth_tenant_logins'];
    }

    public function up(Schema $schema): void
    {
        $schema->dropIndexIfExists('auth_accounts', 'auth_accounts_username_uq');

        if (!$schema->hasTable('auth_tenant_logins')) {
            $schema->create('auth_tenant_logins', TableKind::TENANT, static function (Blueprint $table): void {
                $table->ulid('identity_id');
                $table->string('username', 64);
                $table->string('email', 255)->nullable();
                $table->unique(['tenant_id', 'username']);
                $table->index(['identity_id']);
            });
        }

        if (!$schema->hasTable('auth_accounts') || !$schema->hasTable('users_user_tenants') || !$schema->hasTable('users_user_identities')) {
            return;
        }

        $existing = $schema->select('SELECT identity_id, tenant_id FROM auth_tenant_logins');
        $have = [];
        foreach ($existing as $row) {
            $have[(string) $row['tenant_id'] . ':' . (string) $row['identity_id']] = true;
        }

        $links = $schema->select(
            'SELECT t.tenant_id AS tenant_id, i.identity_id AS identity_id, a.username AS username, a.email AS email'
            . ' FROM users_user_tenants t'
            . ' INNER JOIN users_user_identities i ON i.user_id = t.user_id'
            . ' INNER JOIN auth_accounts a ON a.id = i.identity_id'
            . ' WHERE a.is_platform_admin = 0',
        );
        $now = gmdate('Y-m-d H:i:s.u');
        foreach ($links as $row) {
            $tenantId = (string) ($row['tenant_id'] ?? '');
            $identityId = (string) ($row['identity_id'] ?? '');
            $username = strtolower(trim((string) ($row['username'] ?? '')));
            if ($tenantId === '' || $identityId === '' || $username === '') {
                continue;
            }
            $key = $tenantId . ':' . $identityId;
            if (isset($have[$key])) {
                continue;
            }
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $schema->execute(
                'INSERT INTO auth_tenant_logins (id, tenant_id, identity_id, username, email, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [Ulid::generate(), $tenantId, $identityId, $username, $email !== '' ? $email : null, $now, $now],
            );
            $have[$key] = true;
        }
    }
};
