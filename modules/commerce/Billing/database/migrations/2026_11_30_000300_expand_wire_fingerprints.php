<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        DB::statement(<<<'SQL'
            ALTER TABLE bil_wire_commands
                DROP CONSTRAINT IF EXISTS bil_wire_commands_input_hash_format_check,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT bil_wire_commands_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
            SQL);
        DB::statement('ALTER TABLE bil_wire_commands VALIDATE CONSTRAINT bil_wire_commands_input_hash_format_check');
    }

    public function down(): void
    {
        // Keep the expanded schema and any versioned fingerprints on rollback.
    }
};
