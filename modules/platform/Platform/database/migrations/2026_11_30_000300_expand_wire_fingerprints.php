<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');

        DB::statement(<<<'SQL'
            ALTER TABLE platform_wire_commands
                DROP CONSTRAINT IF EXISTS platform_wire_commands_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT platform_wire_commands_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE platform_wire_commands VALIDATE CONSTRAINT platform_wire_commands_input_hash_format_check');

        DB::statement(<<<'SQL'
            ALTER TABLE lifecycle_acknowledgements
                DROP CONSTRAINT IF EXISTS lifecycle_acknowledgements_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING CASE WHEN input_hash IS NULL THEN NULL ELSE btrim(input_hash) END,
                ADD CONSTRAINT lifecycle_acknowledgements_input_hash_format_check CHECK (input_hash IS NULL OR input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE lifecycle_acknowledgements VALIDATE CONSTRAINT lifecycle_acknowledgements_input_hash_format_check');

        DB::statement(<<<'SQL'
            ALTER TABLE lifecycle_operations
                DROP CONSTRAINT IF EXISTS lifecycle_operations_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT lifecycle_operations_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE lifecycle_operations VALIDATE CONSTRAINT lifecycle_operations_input_hash_format_check');
    }

    public function down(): void
    {
        // Keep the expanded schema and any versioned fingerprints on rollback.
    }
};
