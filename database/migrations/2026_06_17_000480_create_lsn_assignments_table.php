<?php

declare(strict_types=1);

use App\Models\Course\CourseStep;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Lesson\Assignment;
use App\Models\Library\TextbookPage;
use App\Models\Organization\SchoolClass;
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
            $table->string('source', 30);
            $table->foreignUuid('created_by')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->foreignUuid('class_id')
                ->nullable()->index()
                ->constrained(table: (new SchoolClass)->getTable())->nullOnDelete();
            $table->foreignUuid('student_id')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->foreignUuid('material_id')
                ->nullable()->index()
                ->constrained(table: (new Material)->getTable())->nullOnDelete();
            $table->foreignUuid('textbook_page_id')
                ->nullable()->index()
                ->constrained(table: (new TextbookPage)->getTable())->nullOnDelete();
            $table->foreignUuid('course_step_id')
                ->nullable()->index()
                ->constrained(table: (new CourseStep)->getTable())->nullOnDelete();
            $table->string('title')->nullable();
            $table->text('description');
            $table->jsonb('topics')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Assignment)->getTable();
    }
};
