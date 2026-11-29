<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE att_wire_commands
                DROP CONSTRAINT IF EXISTS att_wire_commands_terminal,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT att_wire_commands_terminal CHECK (
                    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
                    AND input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$' AND retain_until >= created_at + interval '30 days'
                ) NOT VALID
            SQL);
        DB::statement('ALTER TABLE att_wire_commands VALIDATE CONSTRAINT att_wire_commands_terminal');
    }

    public function down(): void
    {
        // Keep the expanded schema and any versioned fingerprints on rollback.
    }
};
