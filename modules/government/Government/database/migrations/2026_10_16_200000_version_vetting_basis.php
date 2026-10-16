<?php

declare(strict_types=1);

use Government\Domain\Models\MinistryStaffVerification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new MinistryStaffVerification)->getTable();
        // Existing requests used revision zero; retain their exact snapshot/hash binding.
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->integer('basis_revision')->default(0));
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT gov_basis_revision_nonnegative CHECK (basis_revision >= 0)");
        DB::unprepared("CREATE OR REPLACE FUNCTION gov_verification_version_basis() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
            IF (NEW.basis_revision IS DISTINCT FROM OLD.basis_revision AND
                    (OLD.status <> 'changes_requested' OR NEW.basis_revision <> OLD.basis_revision + 1))
                OR ((NEW.basis_kind IS DISTINCT FROM OLD.basis_kind OR NEW.basis_reference IS DISTINCT FROM OLD.basis_reference
                    OR NEW.basis_file_id IS DISTINCT FROM OLD.basis_file_id OR NEW.requested_until IS DISTINCT FROM OLD.requested_until
                    OR NEW.position IS DISTINCT FROM OLD.position) AND NEW.basis_revision = OLD.basis_revision)
            THEN RAISE EXCEPTION 'Ministry basis changes require a new resubmission revision' USING ERRCODE = '23514'; END IF;
            RETURN NEW; END $$;
            CREATE TRIGGER gov_verification_revision BEFORE UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION gov_verification_version_basis();");
    }

    public function down(): void
    {
        $table = (new MinistryStaffVerification)->getTable();
        // A downgrade must not reuse revision zero for evidence already sent under newer revisions.
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT gov_basis_revision_rollback_safe CHECK (basis_revision = 0)");
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT gov_basis_revision_rollback_safe");
        DB::statement("DROP TRIGGER gov_verification_revision ON {$table}");
        DB::statement('DROP FUNCTION gov_verification_version_basis()');
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('basis_revision'));
    }
};
