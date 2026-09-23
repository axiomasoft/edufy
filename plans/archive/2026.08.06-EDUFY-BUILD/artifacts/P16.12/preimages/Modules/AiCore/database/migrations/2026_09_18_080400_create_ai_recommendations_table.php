<?php

declare(strict_types=1);

use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('kind', 20);
            $table->string('title');
            $table->text('body');
            $table->jsonb('evidence');
            $table->float('confidence')->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->foreignUuid('ai_task_id')->constrained(table: (new AiTask)->getTable())->restrictOnDelete();
            $table->string('status', 10)->default(RecommendationStatus::Draft->value);
            $table->boolean('is_premium')->default(true);
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('parent_viewed_at')->nullable();
            $table->timestampsTz();
            $table->index(['student_id', 'status'], 'ai_recommendations_student_status_idx');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_recommendations_kind_domain CHECK (kind IN ('study_method','focus_topics','methodology_change','aptitude','schedule_adjust'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_recommendations_status_domain CHECK (status IN ({$this->enumValues(RecommendationStatus::cases())}))");
    }

    public function down(): void
    {
        if (Schema::hasTable('jrn_parent_digest')) {
            DB::statement('ALTER TABLE jrn_parent_digest DROP CONSTRAINT IF EXISTS jrn_parent_digest_latest_recommendation_id_foreign');
        }
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiRecommendation)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
