<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('topic_id')->constrained(table: (new KbTopic)->getTable())->restrictOnDelete();
            // Deferred FK to vid_* — obligation P12 (D25).
            $table->uuid('video_ref')->nullable();
            $table->timestampTz('completed_at');
            $table->timestampsTz();
            $table->unique(['student_id', 'topic_id']);
        });
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KbPretrainingCompletion)->getTable();
    }
};
