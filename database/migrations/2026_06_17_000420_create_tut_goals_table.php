<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\Tutoring\LearningGoal;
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
            $table->foreignUuid('tutor_student_id')
                ->nullable()->index()
                ->constrained(table: (new TutorStudent)->getTable())->cascadeOnDelete();
            $table->foreignUuid('course_id')
                ->nullable()->index()
                ->constrained(table: (new Course)->getTable())->nullOnDelete();
            $table->foreignUuid('discipline_id')
                ->nullable()->index()
                ->constrained(table: (new Discipline)->getTable())->nullOnDelete();
            $table->foreignUuid('created_by')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->string('source', 20);
            $table->string('title');
            $table->text('description')->nullable();
            $table->jsonb('weak_topics')->nullable();
            $table->string('priority', 20)->default('medium');
            $table->string('target_metric', 50)->nullable();
            $table->decimal('target_value', 10, 2)->nullable();
            $table->decimal('current_value', 10, 2)->nullable();
            $table->smallInteger('progress_percent')->default(0);
            $table->string('status', 20)->default('active');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LearningGoal)->getTable();
    }
};
