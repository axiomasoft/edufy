<?php

declare(strict_types=1);

use AiCore\Domain\Enums\TchReportStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\TchReport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('author_id')->constrained(table: 'users')->restrictOnDelete();
            $table->string('kind', 20);
            $table->foreignUuid('class_id')->nullable()->constrained(table: 'org_classes')->nullOnDelete();
            $table->foreignUuid('class_subject_id')->nullable()->constrained(table: 'idt_class_subjects')->nullOnDelete();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('source', 10)->default('manual');
            $table->text('raw_transcript')->nullable();
            $table->jsonb('content_json')->nullable();
            $table->text('content_text');
            $table->string('status', 10)->default(TchReportStatus::Draft->value);
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: (new AiTask)->getTable())->nullOnDelete();
            $table->timestampTz('finalized_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT tch_reports_kind_domain CHECK (kind IN ('lesson_report','period_report','incident','parent_meeting','custom'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT tch_reports_source_domain CHECK (source IN ('manual','dictated'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT tch_reports_status_domain CHECK (status IN ({$this->enumValues(TchReportStatus::cases())}))");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TchReport)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
