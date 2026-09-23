<?php

declare(strict_types=1);

use Files\Domain\Models\File;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new File)->getTable(), function (Blueprint $table): void {
            $table->timestampTz('bytes_purged_at')->nullable();
        });
        DB::statement('ALTER TABLE att_files ADD CONSTRAINT att_files_purge_ack CHECK (bytes_purged_at IS NULL OR expires_at IS NOT NULL)');
        DB::statement('CREATE INDEX att_files_pending_purge_idx ON att_files (school_id, created_at, id) WHERE bytes_purged_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS att_files_pending_purge_idx');
        DB::statement('ALTER TABLE att_files DROP CONSTRAINT att_files_purge_ack');
        Schema::table((new File)->getTable(), function (Blueprint $table): void {
            $table->dropColumn('bytes_purged_at');
        });
    }
};
