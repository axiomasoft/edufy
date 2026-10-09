<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktSubmission;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('listing_id')->constrained(table: (new MktListing)->getTable())->restrictOnDelete();
            $table->foreignUuid('submitted_by')->constrained(table: 'users')->restrictOnDelete();
            $table->string('status', 20)->default(MktSubmissionStatus::Submitted->value);
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: (new AiTask)->getTable())->restrictOnDelete();
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('prescreen_verdict', 20)->nullable();
            $table->timestampsTz();
            $table->index(['listing_id', 'created_at'], 'mkt_submissions_listing_created_idx');
            $table->index('status', 'mkt_submissions_status_idx');
        });

        $statuses = $this->enumValues(MktSubmissionStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_submissions_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("CREATE UNIQUE INDEX mkt_submissions_active_listing_uniq ON {$this->table()} (listing_id) WHERE status IN ('submitted','prescreen','in_review','changes_requested')");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktSubmission)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
