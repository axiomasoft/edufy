<?php

declare(strict_types=1);

use AiCore\Domain\Enums\CrisisReviewVerdict;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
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
            $table->timestampTz('detected_at')->useCurrent();
            $table->string('trigger_source', 30);
            $table->string('category', 50);
            $table->decimal('confidence', total: 8, places: 4)->nullable();
            $table->text('transcript_fragment')->nullable();
            $table->string('action_taken', 50);
            $table->timestampTz('parent_notified_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('review_verdict', 30)->nullable();
            $table->text('notes')->nullable();
            $table->string('source_type', 60)->nullable();
            $table->uuid('source_id')->nullable();
            $table->string('source_ref', 40)->nullable();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: (new AiTask)->getTable())->nullOnDelete();
            $table->timestampsTz();
            $table->index('ai_task_id', 'ai_crisis_events_ai_task_idx');
        });

        $verdicts = $this->enumValues(CrisisReviewVerdict::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_crisis_events_review_verdict_domain CHECK (review_verdict IS NULL OR review_verdict IN ({$verdicts}))");
        DB::statement(<<<SQL
            ALTER TABLE {$this->table()} ADD CONSTRAINT ai_crisis_events_source_xor CHECK (
                (source_type IS NULL AND source_id IS NULL AND source_ref IS NULL)
                OR (source_type IS NOT NULL AND ((source_id IS NULL) <> (source_ref IS NULL)))
            )
            SQL);
        DB::statement("CREATE INDEX ai_crisis_events_source_ref_idx ON {$this->table()} (source_type, source_ref)");
        DB::statement("CREATE INDEX ai_crisis_events_unreviewed_idx ON {$this->table()} (detected_at) WHERE reviewed_at IS NULL");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiCrisisEvent)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
