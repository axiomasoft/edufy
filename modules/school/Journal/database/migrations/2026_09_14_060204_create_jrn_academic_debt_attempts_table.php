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
        Schema::create('jrn_academic_debt_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('debt_id')->constrained(table: 'jrn_academic_debts')->restrictOnDelete();
            $table->unsignedSmallInteger('attempt_no');
            $table->date('scheduled_on');
            $table->date('held_on')->nullable();
            $table->boolean('by_commission')->default(false);
            $table->string('commission_ref', 200)->nullable();
            $table->string('result', 15)->nullable();
            $table->foreignUuid('mark_id')->nullable()->constrained(table: 'jrn_marks')->restrictOnDelete();
            $table->foreignUuid('recorded_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['debt_id', 'attempt_no'], 'jrn_debt_attempts_uniq');
        });

        DB::statement("ALTER TABLE jrn_academic_debt_attempts ADD CONSTRAINT jrn_debt_attempts_no_range CHECK (attempt_no IN (1,2)), ADD CONSTRAINT jrn_debt_attempts_commission_rule CHECK (by_commission = (attempt_no = 2)), ADD CONSTRAINT jrn_debt_attempts_result_domain CHECK (result IS NULL OR result IN ('passed','failed','no_show')), ADD CONSTRAINT jrn_debt_attempts_result_sync CHECK ((result IS NOT NULL) = (held_on IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_academic_debt_attempts');
    }
};
