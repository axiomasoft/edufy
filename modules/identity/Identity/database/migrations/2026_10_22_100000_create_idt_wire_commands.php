<?php

declare(strict_types=1);

use Identity\Domain\Models\WireCommand;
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
ALTER TABLE idt_wire_commands ADD CONSTRAINT idt_wire_commands_terminal CHECK (
    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
    AND input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '7 days'
);
CREATE OR REPLACE FUNCTION idt_wire_command_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    RAISE EXCEPTION 'identity command custody is immutable; pending and used outcomes have no automatic expiry';
END;
$body$;
CREATE TRIGGER idt_wire_command_custody BEFORE UPDATE OR DELETE ON idt_wire_commands
    FOR EACH ROW EXECUTE FUNCTION idt_wire_command_custody();
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // Validate every retained outcome before removing any guard or relation.
            DB::statement('ALTER TABLE '.(new WireCommand)->getTable().' ADD CONSTRAINT idt_wire_commands_rollback_safe CHECK (false)');
            Schema::drop((new WireCommand)->getTable());
            DB::statement('DROP FUNCTION idt_wire_command_custody()');
        });
    }
};
