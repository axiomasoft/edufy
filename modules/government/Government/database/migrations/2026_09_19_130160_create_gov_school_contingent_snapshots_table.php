<?php

declare(strict_types=1);

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new GovSchoolContingentSnapshot)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('ministry_id')->nullable()->index()->constrained(table: (new Ministry)->getTable())->nullOnDelete();
            $table->foreignUuid('academic_year_id')->index()->constrained(table: (new AcademicYear)->getTable())->restrictOnDelete();
            $table->date('snapshot_date');
            $table->integer('students_total');
            $table->jsonb('students_by_grade');
            $table->integer('admissions_count')->default(0);
            $table->integer('withdrawals_count')->default(0);
            $table->integer('graduates_count')->default(0);
            $table->integer('staff_total')->nullable();
            $table->jsonb('payload')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampsTz();
            $table->unique(['school_id', 'snapshot_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new GovSchoolContingentSnapshot)->getTable());
    }
};
