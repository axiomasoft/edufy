<?php

declare(strict_types=1);

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\Ministry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new GovMinistrySchoolStatsDaily)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ministry_id')->index()->constrained(table: (new Ministry)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->date('date');
            $table->decimal('attendance_rate', 5, 4)->nullable();
            $table->decimal('avg_mark', 5, 2)->nullable();
            $table->integer('students_active_count')->default(0);
            $table->integer('classes_count')->default(0);
            $table->integer('staff_active_count')->default(0);
            $table->timestampsTz();
            $table->unique(['ministry_id', 'school_id', 'date']);
        });

        $table = (new GovMinistrySchoolStatsDaily)->getTable();
        DB::statement(<<<SQL
            ALTER TABLE {$table} ADD CONSTRAINT gov_stats_k_anonymity CHECK (
                students_active_count = 0
                OR students_active_count >= 5
                OR (students_active_count IS NULL AND attendance_rate IS NULL AND avg_mark IS NULL)
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists((new GovMinistrySchoolStatsDaily)->getTable());
    }
};
