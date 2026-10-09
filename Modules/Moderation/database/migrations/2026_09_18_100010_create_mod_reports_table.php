<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\ReportableType;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('reporter_id')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->string('reportable_type', 60);
            $table->uuid('reportable_id')->nullable();
            $table->string('reportable_ref', 40)->nullable();
            $table->string('reason', 20);
            $table->text('comment')->nullable();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: 'ai_tasks')->restrictOnDelete();
            $table->string('status', 15)->default(ReportStatus::Open->value);
            $table->foreignUuid('resolved_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->string('resolution', 20)->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['reportable_type', 'reportable_id']);
            $table->index(['school_id', 'status']);
        });

        $reasons = $this->enumValues(ReportReason::cases());
        $statuses = $this->enumValues(ReportStatus::cases());
        $resolutions = $this->enumValues(ReportResolution::cases());

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reports_reason_domain CHECK (reason IN ({$reasons}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reports_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reports_resolution_domain CHECK (resolution IS NULL OR resolution IN ({$resolutions}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reports_target_xor CHECK ((reportable_id IS NULL) <> (reportable_ref IS NULL))");
        DB::statement("CREATE INDEX mod_reports_target_ref_idx ON {$this->table()} (reportable_type, reportable_ref)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reports_type_fk FOREIGN KEY (reportable_type) REFERENCES ".(new ReportableType)->getTable().' (type) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Report)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
