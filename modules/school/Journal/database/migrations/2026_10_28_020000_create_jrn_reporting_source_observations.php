<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_reporting_source_observations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('source_revision', 71);
            $table->string('completeness')->default('partial');
            $table->jsonb('row_counts');
            $table->jsonb('gaps');
            $table->timestampTz('observed_at');
            $table->unique(['school_id', 'period_from', 'period_to', 'source_revision'], 'jrn_reporting_observation_revision');
        });
        DB::statement("ALTER TABLE jrn_reporting_source_observations ADD CONSTRAINT jrn_reporting_observation_partial CHECK (completeness = 'partial' AND period_from = period_to)");
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE jrn_reporting_source_observations ADD CONSTRAINT jrn_reporting_observation_rollback CHECK (false)');
            Schema::drop('jrn_reporting_source_observations');
        });
    }
};
