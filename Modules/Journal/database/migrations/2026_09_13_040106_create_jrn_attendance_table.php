<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_attendance', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('class_session_id')->constrained(table: 'jrn_class_sessions')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->date('date');
            $table->string('status', 15);
            $table->smallInteger('minutes_late')->nullable();
            $table->string('excuse_type', 20)->nullable();
            $table->string('comment')->nullable();
            $table->foreignUuid('marked_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['class_session_id', 'student_id'], 'jrn_attendance_session_student_uniq');
            $table->index(['school_id', 'date'], 'jrn_attendance_school_date_idx');
            $table->index(['student_id', 'school_id'], 'jrn_attendance_student_school_idx');
        });
        DB::statement("ALTER TABLE jrn_attendance ADD CONSTRAINT jrn_attendance_status_domain CHECK (status IN ('present', 'absent', 'late', 'excused', 'remote'))");
        DB::statement("ALTER TABLE jrn_attendance ADD CONSTRAINT jrn_attendance_excuse_domain CHECK (excuse_type IS NULL OR excuse_type IN ('sick', 'family', 'school_event', 'other'))");
        DB::statement('ALTER TABLE jrn_attendance ADD CONSTRAINT jrn_attendance_minutes_late_non_negative CHECK (minutes_late IS NULL OR minutes_late >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_attendance');
    }
};
