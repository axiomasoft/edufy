<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Education\Methodology;
use App\Models\Lesson\Lesson;
use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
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
            $table->string('lesson_type', 20)->index();
            $table->string('status', 20)->index();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->foreignUuid('school_id')
                ->nullable()->index()
                ->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('class_id')
                ->nullable()->index()
                ->constrained(table: (new SchoolClass)->getTable())->nullOnDelete();
            $table->foreignUuid('tutor_student_id')
                ->nullable()->index()
                ->constrained(table: (new TutorStudent)->getTable())->nullOnDelete();
            $table->foreignUuid('course_id')
                ->nullable()->index()
                ->constrained(table: (new Course)->getTable())->nullOnDelete();
            $table->foreignUuid('course_step_id')
                ->nullable()->index()
                ->constrained(table: (new CourseStep)->getTable())->nullOnDelete();
            $table->foreignUuid('material_id')
                ->nullable()->index()
                ->constrained(table: (new Material)->getTable())->nullOnDelete();
            $table->integer('textbook_page_from')->nullable();
            $table->integer('textbook_page_to')->nullable();
            $table->foreignUuid('methodology_id')
                ->nullable()->index()
                ->constrained(table: (new Methodology)->getTable())->nullOnDelete();
            // FK на ai_sessions навешивается ALTER-миграцией (цикл lessons ↔ ai_sessions).
            $table->uuid('ai_session_id')->nullable()->index();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_sec')->nullable();
            $table->smallInteger('planned_duration_min')->nullable();
            $table->string('missed_reason', 50)->nullable();
            $table->text('missed_comment')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Lesson)->getTable();
    }
};
