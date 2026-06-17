<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\Tutoring\TutorSchedule;
use App\Models\Tutoring\TutorStudent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tutor_student_id')
                ->index()
                ->constrained(table: (new TutorStudent)->getTable())->cascadeOnDelete();
            $table->foreignUuid('course_id')
                ->nullable()->index()
                ->constrained(table: (new Course)->getTable())->nullOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->string('schedule_type', 20);
            $table->smallInteger('weekday')->nullable();
            $table->time('start_time')->nullable();
            $table->smallInteger('planned_duration_min');
            $table->string('timezone', 50);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamp('next_lesson_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TutorSchedule)->getTable();
    }
};
