<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Enums\ModerationRecordStatus;
use Messenger\Domain\Enums\ModerationVerdict;
use Messenger\Domain\Models\ModerationRecord;
use Moderation\Domain\Models\Report;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('chatom_message_ref', 40)->unique();
            $table->foreignUuid('school_id')->nullable()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('status', 10);
            $table->string('verdict', 15)->nullable();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: 'ai_tasks')->restrictOnDelete();
            $table->foreignUuid('report_id')->nullable()->constrained(table: (new Report)->getTable())->restrictOnDelete();
            $table->foreignUuid('hidden_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'status']);
        });

        $statuses = $this->enumValues(ModerationRecordStatus::cases());
        $verdicts = $this->enumValues(ModerationVerdict::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_moderation_records_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_moderation_records_verdict_domain CHECK (verdict IS NULL OR verdict IN ({$verdicts}))");
    }

    public function down(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ModerationRecord)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
