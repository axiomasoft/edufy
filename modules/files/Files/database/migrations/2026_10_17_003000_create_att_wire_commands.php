<?php

declare(strict_types=1);

use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\WireCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new WireCommand)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->unsignedSmallInteger('http_status');
            $table->jsonb('response_body');
            $table->timestampTz('retain_until');
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE att_wire_commands ADD CONSTRAINT att_wire_commands_terminal CHECK (
    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
    AND input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '30 days'
);
CREATE OR REPLACE FUNCTION att_wire_command_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    RAISE EXCEPTION 'wire command outcome custody is immutable; reconciliation obligations have no automatic expiry';
END;
$body$;
CREATE TRIGGER att_wire_command_custody BEFORE UPDATE OR DELETE ON att_wire_commands
    FOR EACH ROW EXECUTE FUNCTION att_wire_command_custody();
SQL);
        Schema::table((new PreparedAttachment)->getTable(), function (Blueprint $table): void {
            $table->dropUnique(['operation_id']);
            $table->unique(['caller_service', 'operation_id'], 'att_prepared_caller_operation');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // An issued outcome or pending/consumed prepare is custody, including after the minimum retry window.
            // Validate before removing either the immutable guard or the caller namespace.
            DB::statement('ALTER TABLE att_wire_commands ADD CONSTRAINT att_command_custody_rollback_safe CHECK (false)');
            DB::statement('ALTER TABLE att_prepared_attachments ADD CONSTRAINT att_prepare_custody_rollback_safe CHECK (false)');
            Schema::table((new PreparedAttachment)->getTable(), function (Blueprint $table): void {
                $table->dropUnique('att_prepared_caller_operation');
                $table->unique('operation_id');
            });
            DB::statement('ALTER TABLE att_prepared_attachments DROP CONSTRAINT att_prepare_custody_rollback_safe');
            Schema::drop((new WireCommand)->getTable());
            DB::statement('DROP FUNCTION att_wire_command_custody()');
        });
    }
};
