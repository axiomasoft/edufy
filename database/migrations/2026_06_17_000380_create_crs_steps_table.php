<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use App\Models\Education\Material;
use App\Models\Library\TextbookPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')
                ->index()
                ->constrained(table: (new Course)->getTable())->cascadeOnDelete();
            $table->smallInteger('step_number');
            $table->string('title');
            $table->string('type', 30);
            $table->text('content');
            $table->jsonb('topics')->nullable();
            $table->foreignUuid('material_id')
                ->nullable()->index()
                ->constrained(table: (new Material)->getTable())->nullOnDelete();
            $table->foreignUuid('textbook_page_id')
                ->nullable()->index()
                ->constrained(table: (new TextbookPage)->getTable())->nullOnDelete();
            $table->smallInteger('estimated_minutes')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['course_id', 'step_number'], 'crs_steps_course_step_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CourseStep)->getTable();
    }
};
