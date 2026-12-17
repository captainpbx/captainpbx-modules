<?php

declare(strict_types=1);

use CaptainPbx\CaptainCore\Database\Migration\Migration;
use CaptainPbx\CaptainCore\Database\Migration\OwnsTables;
use CaptainPbx\CaptainCore\Database\Schema\Schema;

/** Transcription and voice agents get their own monthly minutes. Both start with the limit they shared before. */
return new class implements Migration, OwnsTables {
    public function module(): string
    {
        return 'captainai';
    }

    public function version(): string
    {
        return '021';
    }

    public function description(): string
    {
        return 'separate_minutes';
    }

    /** @return list<string> */
    public function ownedTables(): array
    {
        return [];
    }

    public function up(Schema $schema): void
    {
        foreach (['captainai_tenant_entitlements', 'captainai_platform_settings'] as $table) {
            if (!$schema->hasTable($table) || !$schema->hasColumn($table, 'monthly_minute_cap')) {
                continue;
            }
            foreach (['transcription_minutes', 'voice_agent_minutes'] as $column) {
                if (!$schema->hasColumn($table, $column)) {
                    $schema->execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' INTEGER NOT NULL DEFAULT 0');
                }
            }
            $schema->execute('UPDATE ' . $table . ' SET transcription_minutes = monthly_minute_cap, voice_agent_minutes = monthly_minute_cap');
            $schema->execute('ALTER TABLE ' . $table . ' DROP COLUMN monthly_minute_cap');
        }
    }
};
