<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE att_prepared_attachments ADD COLUMN status_input_hash
                varchar(64) CONSTRAINT att_prepare_status_hash_hex CHECK (status_input_hash ~ '^[0-9a-f]{64}$');
            CREATE TRIGGER att_prepare_status_hash_custody BEFORE UPDATE OF status_input_hash ON att_prepared_attachments
                FOR EACH ROW WHEN (OLD.status_input_hash IS NOT NULL AND OLD.status_input_hash IS DISTINCT FROM NEW.status_input_hash)
                EXECUTE FUNCTION att_wire_command_custody();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE att_prepared_attachments ADD CONSTRAINT att_prepare_status_custody_rollback_safe CHECK (status_input_hash IS NULL);
            DROP TRIGGER att_prepare_status_hash_custody ON att_prepared_attachments;
            ALTER TABLE att_prepared_attachments DROP COLUMN status_input_hash;
            SQL);
    }
};
