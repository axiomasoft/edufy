<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use App\Models\Course\StudentCourseProgress;
use App\Models\Tutoring\TutorStudent;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('course_id')
                ->index()
                ->constrained(table: (new Course)->getTable())->cascadeOnDelete();
            $table->foreignUuid('tutor_student_id')
                ->nullable()->index()
                ->constrained(table: (new TutorStudent)->getTable())->nullOnDelete();
            $table->foreignUuid('current_step_id')
                ->nullable()->index()
                ->constrained(table: (new CourseStep)->getTable())->nullOnDelete();
            $table->smallInteger('completed_steps')->default(0);
            $table->smallInteger('total_steps')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 20)->default('in_progress');
            $table->timestamp('updated_at')->nullable();

            $table->unique(['student_id', 'course_id'], 'crs_progress_student_course_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new StudentCourseProgress)->getTable();
    }
};
