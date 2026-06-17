<?php

declare(strict_types=1);

use App\Models\AI\Session;
use App\Models\Lesson\Assignment;
use App\Models\Lesson\SessionTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_session_id')
                ->index()
                ->constrained(table: (new Session)->getTable())->cascadeOnDelete();
            $table->foreignUuid('assignment_id')
                ->nullable()->index()
                ->constrained(table: (new Assignment)->getTable())->nullOnDelete();
            $table->text('task_text');
            $table->string('task_source', 30);
            $table->string('status', 20)->default('in_progress');
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('hints_used')->default(0);
            $table->timestamp('started_at')->useCurrent();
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
        return (new SessionTask)->getTable();
    }
};
