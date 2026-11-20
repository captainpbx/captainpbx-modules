<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Blueprint;
use CaptainPbx\CaptainCore\Database\Schema\Schema;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Ulid;

/**
 * People per code with a role: caller (may call the code), notify (portal alert without a call),
 * manager (may acknowledge, clear and mark false alarm). Copies the existing caller lists.
 */
return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captaincode';
    }

    public function version(): string
    {
        return '002';
    }

    public function description(): string
    {
        return 'code_people';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return ['captaincode_code_people'];
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('captaincode_code_people')) {
            $schema->create('captaincode_code_people', TableKind::TENANT, static function (Blueprint $table): void {
                $table->ulid('code_id');
                $table->string('role', 16);
                $table->string('kind', 16);
                $table->ulid('ref_id');
                $table->index(['tenant_id', 'code_id', 'role']);
            });
        }
        if (!$schema->hasTable('captaincode_code_callers')) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s.u');
        foreach ($schema->select('SELECT tenant_id, code_id, kind, ref_id FROM captaincode_code_callers') as $row) {
            $schema->execute(
                'INSERT INTO captaincode_code_people (id, tenant_id, code_id, role, kind, ref_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [Ulid::generate(), (string) $row['tenant_id'], (string) $row['code_id'], 'caller', (string) $row['kind'], (string) $row['ref_id'], $now, $now],
            );
        }
        $schema->execute('DELETE FROM captaincode_code_callers');
    }
};
