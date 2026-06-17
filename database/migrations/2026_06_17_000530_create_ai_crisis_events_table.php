<?php

declare(strict_types=1);

use App\Models\AI\CrisisEvent;
use App\Models\AI\Session;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_session_id')
                ->nullable()->index()
                ->constrained(table: (new Session)->getTable())->nullOnDelete();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->timestamp('detected_at')->useCurrent();
            $table->string('trigger_source', 30);
            $table->string('category', 50);
            $table->float('confidence')->nullable();
            // Минимально необходимый фрагмент (data minimization).
            $table->text('transcript_fragment')->nullable();
            $table->string('action_taken', 50);
            $table->timestamp('parent_notified_at')->nullable();
            $table->foreignUuid('reviewed_by')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_verdict', 30)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Очередь на ручное ревью (SLA ≤ 24 ч).
        DB::statement(
            'CREATE INDEX ai_crisis_events_unreviewed_idx ON '.$this->table().
            ' (detected_at) WHERE reviewed_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CrisisEvent)->getTable();
    }
};
