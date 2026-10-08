<?php

declare(strict_types=1);

use Files\Domain\Models\File;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $verifications = (new MinistryStaffVerification)->getTable();
        $staff = (new MinistryStaff)->getTable();
        Schema::create($verifications, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('ministry_id')->constrained(table: (new Ministry)->getTable())->restrictOnDelete();
            $table->foreignUuid('submitted_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->string('status', 20)->default('submitted');
            $table->string('basis_kind', 20);
            $table->string('basis_reference', 200);
            $table->foreignUuid('basis_file_id')->nullable()->constrained(table: (new File)->getTable())->restrictOnDelete();
            $table->date('requested_until');
            $table->string('position', 100)->nullable();
            $table->boolean('basis_verified_offline')->default(false);
            $table->timestampTz('basis_verified_at')->nullable();
            $table->string('request_id', 100)->nullable();
            $table->string('case_id', 100)->nullable();
            $table->boolean('prescreen_completed')->default(false);
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestampTz('submitted_at');
            $table->timestampTz('prescreen_started_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'user_id', 'ministry_id'], 'gov_verification_pair_unique');
            $table->index(['ministry_id', 'status']);
        });
        DB::statement("ALTER TABLE {$verifications} ADD CONSTRAINT gov_verification_status CHECK (status IN ('submitted','prescreen','prescreen_hold','in_review','changes_requested','approved','rejected','withdrawn'))");
        DB::statement("ALTER TABLE {$verifications} ADD CONSTRAINT gov_verification_basis CHECK (basis_kind IN ('order','power_of_attorney','employment') AND length(trim(basis_reference)) > 0)");
        DB::statement("ALTER TABLE {$verifications} ADD CONSTRAINT gov_verification_approval CHECK (status <> 'approved' OR (reviewed_by IS NOT NULL AND reviewed_by <> user_id AND resolved_at IS NOT NULL AND basis_verified_at IS NOT NULL AND prescreen_completed AND (basis_file_id IS NOT NULL OR basis_verified_offline)))");
        DB::statement("CREATE UNIQUE INDEX gov_verification_open_unique ON {$verifications} (user_id,ministry_id) WHERE status NOT IN ('approved','rejected','withdrawn')");
        Schema::table($staff, function (Blueprint $table) use ($verifications): void {
            $table->dropUnique(['user_id', 'ministry_id']);
            $table->uuid('verification_id')->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->unique('verification_id');
            $table->foreign(['verification_id', 'user_id', 'ministry_id'], 'gov_staff_matching_verification')
                ->references(['id', 'user_id', 'ministry_id'])->on($verifications)->restrictOnDelete();
        });
        // Existing active rows cannot be silently legitimized by this migration.
        DB::statement("ALTER TABLE {$staff} ADD CONSTRAINT gov_staff_bounded_verified CHECK (NOT is_active OR (verification_id IS NOT NULL AND expires_at IS NOT NULL AND appointed_at IS NOT NULL AND expires_at >= appointed_at))");
        DB::statement("CREATE UNIQUE INDEX gov_staff_active_unique ON {$staff} (user_id,ministry_id) WHERE is_active");
        DB::unprepared("CREATE OR REPLACE FUNCTION gov_staff_preserve_history() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
            IF NEW.user_id IS DISTINCT FROM OLD.user_id OR NEW.ministry_id IS DISTINCT FROM OLD.ministry_id
               OR NEW.verification_id IS DISTINCT FROM OLD.verification_id OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
               OR NEW.appointed_at IS DISTINCT FROM OLD.appointed_at OR (NOT OLD.is_active AND NEW.is_active)
            THEN RAISE EXCEPTION 'Ministry renewal requires a new verified membership' USING ERRCODE = '23514'; END IF;
            RETURN NEW; END $$;
            CREATE TRIGGER gov_staff_history BEFORE UPDATE ON {$staff} FOR EACH ROW EXECUTE FUNCTION gov_staff_preserve_history();");
        // The FSM writes its final status after its Action. Check both sides at
        // commit so an active unapproved grant can never escape the transaction.
        DB::unprepared("CREATE OR REPLACE FUNCTION gov_staff_require_approved() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
            IF EXISTS (SELECT 1 FROM {$staff} s JOIN {$verifications} v ON v.id = s.verification_id
                WHERE s.user_id = NEW.user_id AND s.ministry_id = NEW.ministry_id AND s.is_active
                AND (v.status <> 'approved' OR s.expires_at > v.requested_until))
            THEN RAISE EXCEPTION 'Active ministry membership requires approved bounded evidence' USING ERRCODE = '23514'; END IF;
            RETURN NULL; END $$;
            CREATE CONSTRAINT TRIGGER gov_staff_approved AFTER INSERT OR UPDATE ON {$staff}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gov_staff_require_approved();
            CREATE CONSTRAINT TRIGGER gov_verification_active_approved AFTER UPDATE ON {$verifications}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gov_staff_require_approved();");
        DB::unprepared("CREATE OR REPLACE FUNCTION gov_verification_preserve_basis() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
            IF NEW.user_id IS DISTINCT FROM OLD.user_id OR NEW.ministry_id IS DISTINCT FROM OLD.ministry_id
                OR (OLD.status IN ('approved','rejected','withdrawn') AND
                    (NEW.basis_kind IS DISTINCT FROM OLD.basis_kind OR NEW.basis_reference IS DISTINCT FROM OLD.basis_reference
                     OR NEW.basis_file_id IS DISTINCT FROM OLD.basis_file_id OR NEW.requested_until IS DISTINCT FROM OLD.requested_until
                     OR NEW.prescreen_completed IS DISTINCT FROM OLD.prescreen_completed
                     OR NEW.basis_verified_at IS DISTINCT FROM OLD.basis_verified_at
                     OR NEW.basis_verified_offline IS DISTINCT FROM OLD.basis_verified_offline))
            THEN RAISE EXCEPTION 'Resolved ministry evidence is immutable' USING ERRCODE = '23514'; END IF;
            RETURN NEW; END $$;
            CREATE TRIGGER gov_verification_basis BEFORE UPDATE ON {$verifications} FOR EACH ROW EXECUTE FUNCTION gov_verification_preserve_basis();");
    }

    public function down(): void
    {
        $staff = (new MinistryStaff)->getTable();
        $verifications = (new MinistryStaffVerification)->getTable();
        DB::statement("DROP TRIGGER gov_staff_approved ON {$staff}");
        DB::statement("DROP TRIGGER gov_verification_active_approved ON {$verifications}");
        DB::statement('DROP FUNCTION gov_staff_require_approved()');
        DB::statement("DROP TRIGGER gov_verification_basis ON {$verifications}");
        DB::statement('DROP FUNCTION gov_verification_preserve_basis()');
        DB::statement("DROP TRIGGER gov_staff_history ON {$staff}");
        DB::statement('DROP FUNCTION gov_staff_preserve_history()');
        DB::statement('DROP INDEX gov_staff_active_unique');
        DB::statement("ALTER TABLE {$staff} DROP CONSTRAINT gov_staff_bounded_verified");
        Schema::table($staff, function (Blueprint $table): void {
            $table->dropForeign('gov_staff_matching_verification');
            $table->dropColumn(['verification_id', 'expires_at']);
            // Rollback fails closed when history cannot fit the previous schema.
            $table->unique(['user_id', 'ministry_id']);
        });
        Schema::dropIfExists((new MinistryStaffVerification)->getTable());
    }
};
