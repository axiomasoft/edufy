<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained(table: 'users')->cascadeOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: 'org_schools')->nullOnDelete();
            $table->foreignUuid('class_id')->nullable()->constrained(table: 'org_classes')->nullOnDelete();
            $table->foreignUuid('discipline_id')->nullable()->constrained(table: 'edu_disciplines')->nullOnDelete();
            $table->foreignUuid('kb_topic_id')->nullable()->constrained(table: 'kb_topics')->nullOnDelete();
            $table->foreignUuid('cnt_module_id')->nullable()->constrained(table: 'cnt_modules')->nullOnDelete();
            $table->string('realtime_media_mode', 20)->nullable();
            $table->string('external_session_id', 120)->nullable();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: 'ai_tasks')->nullOnDelete();
            $table->unsignedSmallInteger('tasks_total')->default(0);
            $table->unsignedSmallInteger('tasks_completed')->default(0);
            $table->unsignedSmallInteger('hint_requests')->default(0);
            $table->unsignedSmallInteger('self_corrections')->default(0);
            $table->decimal('attention_avg', total: 8, places: 4)->nullable();
            $table->string('llm_model', 100)->nullable();
            $table->string('vlm_model', 100)->nullable();
            $table->string('stt_provider', 50)->nullable();
            $table->timestampTz('started_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->integer('duration_sec')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestampsTz();
            $table->index(['school_id', 'started_at'], 'ai_sessions_school_started_idx');
            $table->index(['student_id', 'started_at'], 'ai_sessions_student_started_idx');
            $table->index(['status', 'started_at'], 'ai_sessions_status_started_idx');
        });

        $mediaModes = $this->enumValues(['hybrid', 'avatar_stream', 'library_assist', 'audio_only']);
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_sessions_realtime_media_mode_domain CHECK (realtime_media_mode IS NULL OR realtime_media_mode IN ({$mediaModes}))");

        $statuses = $this->enumValues(['active', 'ended', 'aborted', 'expired']);
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_sessions_status_domain CHECK (status IN ({$statuses}))");

        DB::statement("CREATE INDEX ai_sessions_active_status_idx ON {$this->table()} (status) WHERE status = 'active'");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return 'ai_sessions';
    }

    /** @param list<string> $values */
    private function enumValues(array $values): string
    {
        return implode(',', array_map(fn (string $value): string => "'{$value}'", $values));
    }
};
