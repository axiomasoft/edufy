<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('academic_year_id')->index()->constrained(table: (new AcademicYear)->getTable())->restrictOnDelete();
            $table->date('date');
            $table->string('day_type', 20);
            $table->smallInteger('grade')->nullable();
            $table->foreignUuid('class_id')->nullable()->index()->constrained(table: (new SchoolClass)->getTable())->restrictOnDelete();
            $table->smallInteger('moved_from_weekday')->nullable();
            $table->string('comment')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_calendar_days_scope_uniq UNIQUE NULLS NOT DISTINCT (school_id, date, grade, class_id)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_calendar_days_scope_level CHECK (NOT (grade IS NOT NULL AND class_id IS NOT NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_calendar_days_type_domain CHECK (day_type IN ('study_moved','holiday','vacation','exam','event','quarantine','distance'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_calendar_days_grade_range CHECK (grade IS NULL OR grade BETWEEN 1 AND 11)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_calendar_days_moved_weekday CHECK ((day_type = 'study_moved') = (moved_from_weekday IS NOT NULL) AND (moved_from_weekday IS NULL OR moved_from_weekday BETWEEN 1 AND 7))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CalendarDay)->getTable();
    }
};
