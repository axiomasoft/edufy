<?php

declare(strict_types=1);

use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new PromotionFact)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->index();
            $table->uuid('student_id')->index();
            $table->foreignUuid('from_enrollment_id')->constrained(table: (new StudentEnrollment)->getTable())->restrictOnDelete();
            $table->foreignUuid('to_enrollment_id')->nullable()->index()->constrained(table: (new StudentEnrollment)->getTable())->restrictOnDelete();
            // Historical source-year/grade snapshots, validated through SchoolOrg.
            $table->uuid('academic_year_id');
            $table->unsignedSmallInteger('source_grade');
            $table->string('stage', 20);
            $table->string('edge', 50);
            $table->timestampsTz();
            $table->unique(['from_enrollment_id', 'stage']);
        });
        $table = (new PromotionFact)->getTable();
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT idt_promotion_facts_edge CHECK ((stage = 'annual' AND edge IN ('promotion.promote', 'promotion.retain', 'promotion.graduate', 'promotion.promote_conditionally')) OR (stage = 'debt_resolution' AND edge IN ('promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt')))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT idt_promotion_facts_target CHECK ((edge = 'promotion.graduate' AND to_enrollment_id IS NULL) OR (edge <> 'promotion.graduate' AND to_enrollment_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists((new PromotionFact)->getTable());
    }
};
