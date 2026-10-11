<?php

declare(strict_types=1);

use Files\Domain\Models\Binding;
use Files\Domain\Models\PreparedAttachment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B3.2 binding rows. commit_binding_v1 itself is installed by tools/bin/db (owner files_k2).
 */
return new class extends Migration
{
    public function up(): void
    {
        $prepared = (new PreparedAttachment)->getTable();
        Schema::table($prepared, function (Blueprint $table): void {
            $table->timestampTz('consumed_at')->nullable();
            $table->char('consumed_request_hash', 64)->nullable();
        });
        DB::statement("ALTER TABLE {$prepared} ADD CONSTRAINT att_prepared_consumed_sync CHECK ((consumed_at IS NULL) = (consumed_request_hash IS NULL))");
        DB::statement("ALTER TABLE {$prepared} ADD CONSTRAINT att_prepared_request_hash_hex CHECK (consumed_request_hash IS NULL OR consumed_request_hash ~ '^[0-9a-f]{64}$')");

        Schema::create((new Binding)->getTable(), function (Blueprint $table) use ($prepared): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('prepared_id')->constrained($prepared)->restrictOnDelete();
            $table->uuid('file_version_id');
            $table->string('object_type');
            $table->uuid('object_id');
            $table->uuid('actor_account_id');
            $table->string('caller_service', 40);
            $table->string('scope_type', 40);
            $table->string('scope_id', 64)->nullable();
            $table->string('purpose', 80);
            $table->unsignedInteger('object_revision')->nullable();
            $table->unsignedInteger('version_number');
            $table->unsignedInteger('scan_revision');
            $table->timestampTz('bound_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->unique(['prepared_id', 'file_version_id']);
            $table->index('file_version_id');
        });
        DB::unprepared(<<<'SQL'
CREATE TRIGGER k1_canonical_reference_binding BEFORE INSERT OR UPDATE ON att_bindings
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('actor_account_id');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference_binding ON att_bindings;
SQL);
        Schema::dropIfExists((new Binding)->getTable());
        $prepared = (new PreparedAttachment)->getTable();
        DB::statement("ALTER TABLE {$prepared} DROP CONSTRAINT IF EXISTS att_prepared_consumed_sync");
        DB::statement("ALTER TABLE {$prepared} DROP CONSTRAINT IF EXISTS att_prepared_request_hash_hex");
        Schema::table($prepared, function (Blueprint $table): void {
            $table->dropColumn(['consumed_at', 'consumed_request_hash']);
        });
    }
};
