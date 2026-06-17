<?php

declare(strict_types=1);

use App\Models\AI\Session;
use App\Models\Education\Discipline;
use App\Models\Education\Methodology;
use App\Models\Lesson\Lesson;
use App\Models\Library\DigitalTextbook;
use App\Models\Organization\School;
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
            $table->foreignUuid('lesson_id')
                ->nullable()->index()
                ->constrained(table: (new Lesson)->getTable())->nullOnDelete();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('school_id')
                ->nullable()->index()
                ->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('class_id')
                ->nullable()->index()
                ->constrained(table: (new SchoolClass)->getTable())->nullOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->foreignUuid('methodology_id')
                ->nullable()->index()
                ->constrained(table: (new Methodology)->getTable())->nullOnDelete();
            $table->integer('current_textbook_page')->nullable();
            $table->foreignUuid('textbook_id')
                ->nullable()->index()
                ->constrained(table: (new DigitalTextbook)->getTable())->nullOnDelete();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_sec')->nullable();
            $table->float('attention_avg')->nullable();
            $table->smallInteger('tasks_total')->default(0);
            $table->smallInteger('tasks_completed')->default(0);
            $table->smallInteger('hint_requests')->default(0);
            $table->smallInteger('self_corrections')->default(0);
            $table->string('llm_model', 100)->nullable();
            $table->string('vlm_model', 100)->nullable();
            $table->string('stt_provider', 50)->nullable();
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
        return (new Session)->getTable();
    }
};
