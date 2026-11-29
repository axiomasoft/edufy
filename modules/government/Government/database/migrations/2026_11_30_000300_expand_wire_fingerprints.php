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
            ALTER TABLE gov_vetting_approval_intents
                DROP CONSTRAINT IF EXISTS gov_vetting_intent_shape,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT gov_vetting_intent_shape CHECK (
                    caller_service = 'identity' AND basis_revision >= 0 AND jsonb_typeof(snapshot) = 'object'
                    AND jsonb_typeof(approval) = 'object' AND jsonb_typeof(file_version_ids) = 'array'
                    AND jsonb_array_length(file_version_ids) = 1 AND input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$'
                    AND prepare_input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '30 days'
                    AND state IN ('prepare_unknown','prepared','conflict','expired','approved')
                    AND (state NOT IN ('prepared','expired','approved') OR expires_at IS NOT NULL)
                ) NOT VALID
            SQL);
        DB::statement('ALTER TABLE gov_vetting_approval_intents VALIDATE CONSTRAINT gov_vetting_intent_shape');

        DB::statement(<<<'SQL'
            ALTER TABLE gov_vetting_commands
                DROP CONSTRAINT IF EXISTS gov_vetting_command_terminal,
                ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash),
                ADD CONSTRAINT gov_vetting_command_terminal CHECK (
                    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
                    AND input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$' AND retain_until >= created_at + interval '30 days'
                ) NOT VALID
            SQL);
        DB::statement('ALTER TABLE gov_vetting_commands VALIDATE CONSTRAINT gov_vetting_command_terminal');
    }

    public function down(): void
    {
        // Keep the expanded schema and any versioned fingerprints on rollback.
    }
};
