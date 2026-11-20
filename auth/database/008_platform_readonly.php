<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'auth';
    }

    public function version(): string
    {
        return '008';
    }

    public function description(): string
    {
        return 'platform_readonly';
    }

    /**
     * @return list<string>
     */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('auth_accounts') && !$schema->hasColumn('auth_accounts', 'platform_readonly')) {
            $schema->addBooleanColumn('auth_accounts', 'platform_readonly', false);
        }
    }
};
