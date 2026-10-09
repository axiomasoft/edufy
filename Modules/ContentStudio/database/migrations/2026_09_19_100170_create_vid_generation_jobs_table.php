<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained(table: (new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('scene_id')->nullable()->constrained(table: (new VidScene)->getTable())->restrictOnDelete();
            $table->string('job_type', 20);
            $table->string('provider_adapter', 40);
            $table->string('status', 15)->default(VidJobStatus::Queued->value);
            $table->smallInteger('attempt')->default(1);
            $table->foreignUuid('ai_task_id')->constrained(table: (new AiTask)->getTable())->restrictOnDelete();
            $table->uuid('output_asset_id')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['module_id', 'status']);
            $table->index(['job_type', 'status']);
        });

        $jobTypes = $this->enumValues(VidJobType::cases());
        $statuses = $this->enumValues(VidJobStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT vid_generation_jobs_job_type_domain CHECK (job_type IN ({$jobTypes}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT vid_generation_jobs_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new VidGenerationJob)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
