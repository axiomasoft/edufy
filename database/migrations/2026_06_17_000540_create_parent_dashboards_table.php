<?php

declare(strict_types=1);

use App\Models\Analytics\ParentDashboard;
use App\Models\Course\Course;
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
            $table->foreignUuid('parent_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->string('dashboard_type', 20);
            $table->timestamp('last_lesson_at')->nullable();
            $table->timestamp('next_lesson_at')->nullable();
            $table->smallInteger('active_goals_count')->default(0);
            $table->smallInteger('completed_goals_count')->default(0);
            $table->foreignUuid('current_course_id')
                ->nullable()->index()
                ->constrained(table: (new Course)->getTable())->nullOnDelete();
            $table->jsonb('weak_topics')->nullable();
            $table->smallInteger('avg_progress_percent')->nullable();
            $table->text('last_summary')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ParentDashboard)->getTable();
    }
};
