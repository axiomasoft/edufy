<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Tutoring\TutoringRegistration;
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
            $table->foreignUuid('registration_id')
                ->index()
                ->constrained(table: (new TutoringRegistration)->getTable())->cascadeOnDelete();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('discipline_id')
                ->nullable()->index()
                ->constrained(table: (new Discipline)->getTable())->nullOnDelete();
            $table->string('learning_mode', 30);
            $table->foreignUuid('material_id')
                ->nullable()->index()
                ->constrained(table: (new Material)->getTable())->nullOnDelete();
            $table->foreignUuid('course_id')
                ->nullable()->index()
                ->constrained(table: (new Course)->getTable())->nullOnDelete();
            $table->smallInteger('grade')->nullable();
            $table->jsonb('weak_topics')->nullable();
            // FK на tut_goals навешивается ALTER-миграцией (цикл students ↔ goals).
            $table->uuid('primary_goal_id')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TutorStudent)->getTable();
    }
};
