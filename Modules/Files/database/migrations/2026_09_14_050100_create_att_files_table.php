<?php

declare(strict_types=1);

use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new File)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('uploaded_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->string('attachable_type')->nullable();
            $table->uuid('attachable_id')->nullable();
            $table->string('disk', 30);
            $table->string('storage_key', 500);
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->string('kind', 10);
            $table->string('scan_status', 10)->default('pending');
            $table->string('visibility', 15)->default('participants');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('retention_hold_until')->nullable();
            $table->string('retention_hold_reason', 30)->nullable();
            $table->timestampsTz();
            $table->index(['attachable_type', 'attachable_id']);
            $table->index('expires_at');
            $table->index(['created_at', 'kind']);
            $table->index(['school_id', 'created_at']);
            $table->index('retention_hold_until');
        });

        $name = (new File)->getTable();
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT att_files_kind_domain CHECK (kind IN ('image', 'video', 'audio', 'document', 'other'))");
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT att_files_scan_status_domain CHECK (scan_status IN ('pending', 'clean', 'infected', 'skipped'))");
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT att_files_visibility_domain CHECK (visibility IN ('private', 'participants', 'school', 'public'))");
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT att_files_retention_hold_sync CHECK ((retention_hold_until IS NULL) = (retention_hold_reason IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists((new File)->getTable());
    }
};
