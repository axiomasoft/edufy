<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->string('purpose', 32)->default('erasure');
            $table->jsonb('scope')->default('{}');
            $table->jsonb('required_owners')->default('[]');
            $table->unsignedInteger('version')->default(1);
        });
        DB::statement('ALTER TABLE erasure_requests DROP CONSTRAINT erasure_requests_status_check');
        DB::statement("ALTER TABLE erasure_requests ADD CONSTRAINT erasure_requests_status_check CHECK (status IN ('received','in_progress','pending','blocked','completed','rejected'))");
        DB::statement('DROP INDEX erasure_requests_one_open_subject');
        DB::statement("CREATE UNIQUE INDEX erasure_requests_one_open_subject ON erasure_requests (subject_user_id) WHERE status IN ('received','in_progress','pending','blocked')");

        Schema::create('lifecycle_commands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained('erasure_requests')->cascadeOnDelete();
            $table->string('owner', 32);
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('pending');
            $table->jsonb('checkpoint')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->string('disposition', 20)->nullable();
            $table->timestampsTz();
            $table->unique(['request_id', 'owner', 'version']);
        });
        DB::statement("ALTER TABLE lifecycle_commands ADD CONSTRAINT lifecycle_commands_status_check CHECK (status IN ('pending','dispatched','deleted','retained','held','blocked','uncertain'))");
        DB::statement("ALTER TABLE lifecycle_commands ADD CONSTRAINT lifecycle_commands_disposition_check CHECK (disposition IS NULL OR disposition IN ('deleted','retained','held','blocked','uncertain'))");

        Schema::create('lifecycle_acknowledgements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained('erasure_requests')->cascadeOnDelete();
            $table->foreignUuid('command_id')->constrained('lifecycle_commands')->cascadeOnDelete();
            $table->string('owner', 32);
            $table->unsignedInteger('version');
            $table->string('disposition', 20);
            $table->uuid('operation_id')->nullable();
            $table->string('input_hash', 64)->nullable();
            $table->jsonb('entry_ids')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at');
            $table->unique(['command_id', 'version']);
            $table->unique('operation_id');
        });
        DB::statement("ALTER TABLE lifecycle_acknowledgements ADD CONSTRAINT lifecycle_acknowledgements_disposition_check CHECK (disposition IN ('deleted','retained','held','blocked','uncertain'))");

        Schema::create('lifecycle_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller_service', 64);
            $table->uuid('operation_id');
            $table->string('input_hash', 64);
            $table->jsonb('response');
            $table->timestampTz('created_at');
            $table->unique(['caller_service', 'operation_id']);
        });

        Schema::create('lifecycle_subject_evidence', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subject_id');
            $table->foreignUuid('command_id')->constrained('lifecycle_commands')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('disposition', 20);
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at');
            $table->unique(['subject_id', 'version']);
        });
        DB::statement("ALTER TABLE lifecycle_subject_evidence ADD CONSTRAINT lifecycle_subject_evidence_disposition_check CHECK (disposition IN ('deleted','retained','held','blocked','uncertain'))");

        Schema::create('lifecycle_directory_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('command_id')->constrained('lifecycle_commands')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('entry_ids');
            $table->boolean('current')->default(false);
            $table->timestampTz('created_at');
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON lifecycle_subject_evidence
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('subject_id');
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        DB::unprepared('DROP TRIGGER IF EXISTS k1_canonical_reference ON lifecycle_subject_evidence');
        Schema::dropIfExists('lifecycle_directory_entries');
        Schema::dropIfExists('lifecycle_subject_evidence');
        Schema::dropIfExists('lifecycle_operations');
        Schema::dropIfExists('lifecycle_acknowledgements');
        Schema::dropIfExists('lifecycle_commands');
        DB::table('erasure_requests')->whereIn('status', ['pending', 'blocked'])->update(['status' => 'in_progress']);
        DB::statement("UPDATE erasure_requests SET status = 'in_progress' WHERE status IN ('pending', 'blocked')");
        DB::statement('DROP INDEX IF EXISTS erasure_requests_one_open_subject');
        DB::statement('ALTER TABLE erasure_requests DROP CONSTRAINT IF EXISTS erasure_requests_status_check');
        DB::statement("ALTER TABLE erasure_requests ADD CONSTRAINT erasure_requests_status_check CHECK (status IN ('received','in_progress','completed','rejected'))");
        DB::statement("CREATE UNIQUE INDEX erasure_requests_one_open_subject ON erasure_requests (subject_user_id) WHERE status IN ('received','in_progress')");
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->dropColumn(['purpose', 'scope', 'required_owners', 'version']);
        });
    }
};
