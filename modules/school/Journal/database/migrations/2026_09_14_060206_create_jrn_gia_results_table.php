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
        Schema::create('jrn_gia_results', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('admission_id')->constrained(table: 'jrn_gia_admissions')->restrictOnDelete();
            $table->foreignUuid('discipline_id')->constrained(table: 'edu_disciplines')->restrictOnDelete();
            $table->string('exam_form', 10);
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->date('held_on');
            $table->unsignedSmallInteger('score')->nullable();
            $table->unsignedSmallInteger('mark')->nullable();
            $table->boolean('passed')->nullable();
            $table->string('external_ref', 60)->nullable();
            $table->timestampsTz();
            $table->unique(['admission_id', 'discipline_id', 'attempt'], 'jrn_gia_results_uniq');
            $table->index(['school_id', 'held_on'], 'jrn_gia_results_school_year_idx');
        });

        DB::statement("ALTER TABLE jrn_gia_results ADD CONSTRAINT jrn_gia_results_form_domain CHECK (exam_form IN ('oge','gve','ege')), ADD CONSTRAINT jrn_gia_results_attempt_range CHECK (attempt >= 1), ADD CONSTRAINT jrn_gia_results_mark_range CHECK (mark IS NULL OR mark BETWEEN 2 AND 5), ADD CONSTRAINT jrn_gia_results_score_range CHECK (score IS NULL OR score BETWEEN 0 AND 100)");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_gia_results');
    }
};
