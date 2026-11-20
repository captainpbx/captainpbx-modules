<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

/** Captain Code is for any organization with emergency codes: hospital_name → organization_name. */
return new class implements Migration {
    public function module(): string
    {
        return 'captaincode';
    }

    public function version(): string
    {
        return '003';
    }

    public function description(): string
    {
        return 'organization_name';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasColumn('captaincode_settings', 'hospital_name') && !$schema->hasColumn('captaincode_settings', 'organization_name')) {
            $schema->renameColumn('captaincode_settings', 'hospital_name', 'organization_name');
        }
    }
};
