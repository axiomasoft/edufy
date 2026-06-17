<?php

declare(strict_types=1);

use App\Models\AI\Session;
use App\Models\AI\VlmResult;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonScreenshot;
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
            $table->foreignUuid('lesson_id')
                ->index()
                ->constrained(table: (new Lesson)->getTable())->cascadeOnDelete();
            $table->foreignUuid('ai_session_id')
                ->index()
                ->constrained(table: (new Session)->getTable())->cascadeOnDelete();
            $table->timestamp('taken_at')->useCurrent();
            $table->string('trigger_type', 30);
            $table->string('image_hash', 64)->nullable();
            $table->foreignUuid('vlm_result_id')
                ->nullable()->index()
                ->constrained(table: (new VlmResult)->getTable())->nullOnDelete();
            $table->integer('page_number')->nullable();
            $table->foreignUuid('textbook_page_id')
                ->nullable()->index()
                ->constrained(table: (new TextbookPage)->getTable())->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LessonScreenshot)->getTable();
    }
};
