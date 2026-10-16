<?php

declare(strict_types=1);

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new GovMinistrySchoolStatsDaily)->getTable(), fn (Blueprint $table) => $table->jsonb('source_provenance')->nullable());
    }

    public function down(): void
    {
        $table = (new GovMinistrySchoolStatsDaily)->getTable();
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT daily_provenance_rollback_safe CHECK (source_provenance IS NULL)");
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT daily_provenance_rollback_safe");
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('source_provenance'));
    }
};
