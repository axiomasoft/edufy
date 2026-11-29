<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        NotificationsAdmission::require('notifications.migrations.execute');

        DB::statement(<<<'SQL'
            ALTER TABLE ntf_wire_commands
                DROP CONSTRAINT IF EXISTS ntf_wire_commands_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT ntf_wire_commands_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE ntf_wire_commands VALIDATE CONSTRAINT ntf_wire_commands_input_hash_format_check');

        DB::statement(<<<'SQL'
            ALTER TABLE notification_external_intents
                DROP CONSTRAINT IF EXISTS notification_external_intents_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT notification_external_intents_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE notification_external_intents VALIDATE CONSTRAINT notification_external_intents_input_hash_format_check');
    }

    public function down(): void
    {
        // Keep the expanded schema and any versioned fingerprints on rollback.
    }
};
