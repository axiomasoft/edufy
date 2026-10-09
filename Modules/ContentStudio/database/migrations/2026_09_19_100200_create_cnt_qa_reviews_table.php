<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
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
            $table->foreignUuid('module_id')->unique()->constrained(table: (new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('reviewed_by')->constrained(table: 'users')->restrictOnDelete();
            $table->string('verdict', 15);
            $table->boolean('consistency_ok');
            $table->text('notes')->nullable();
            $table->timestampTz('reviewed_at');
            $table->timestampsTz();
        });

        $verdicts = $this->enumValues(QaReviewVerdict::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT cnt_qa_reviews_verdict_domain CHECK (verdict IN ({$verdicts}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CntQaReview)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
