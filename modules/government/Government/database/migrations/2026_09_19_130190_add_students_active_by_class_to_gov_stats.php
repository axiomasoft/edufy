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
        $table = (new GovMinistrySchoolStatsDaily)->getTable();
        Schema::table($table, function (Blueprint $table): void {
            $table->jsonb('students_active_by_class')->nullable()->after('students_active_count');
        });
        DB::statement("ALTER TABLE {$table} ALTER COLUMN students_active_count DROP NOT NULL");
        DB::statement("ALTER TABLE {$table} ALTER COLUMN students_active_count DROP DEFAULT");
    }

    public function down(): void
    {
        Schema::table((new GovMinistrySchoolStatsDaily)->getTable(), function (Blueprint $table): void {
            $table->dropColumn('students_active_by_class');
        });
    }
};
