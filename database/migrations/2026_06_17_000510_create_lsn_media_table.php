<?php

declare(strict_types=1);

use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonMedia;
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
            $table->string('media_type', 20);
            $table->text('storage_url');
            $table->string('storage_key', 500);
            $table->integer('duration_sec')->nullable();
            $table->bigInteger('file_size_bytes')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LessonMedia)->getTable();
    }
};
