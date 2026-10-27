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
        Schema::create('gov_school_fact_inputs', function (Blueprint $table): void {
            $table->uuid('school_id');
            $table->string('form', 32);
            $table->date('period_from');
            $table->date('period_to');
            $table->bigInteger('source_generation');
            $table->timestampTz('source_computed_at', 6);
            $table->jsonb('result');
            $table->uuid('event_id')->nullable();
            $table->timestampsTz();
            $table->primary(['school_id', 'form', 'period_from', 'period_to'], 'gov_school_fact_inputs_key');
        });
        Schema::create('gov_school_fact_backfills', function (Blueprint $table): void {
            $table->uuid('school_id');
            $table->char('request_hash', 64);
            $table->uuid('operation_id')->unique();
            $table->jsonb('request');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
            $table->primary(['school_id', 'request_hash']);
        });
        DB::statement("ALTER TABLE gov_school_fact_inputs ADD CONSTRAINT gov_school_fact_inputs_shape CHECK (
            form IN ('daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts')
            AND period_from <= period_to AND source_generation >= 0
            AND jsonb_typeof(result) = 'object'
            AND result->'meta'->>'school_id' = school_id::text
            AND result->'meta'->>'form' = form
        )");
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // Take DDL locks before checking either table. Never discard facts or resumable requests.
            DB::statement('ALTER TABLE gov_school_fact_inputs ADD CONSTRAINT gov_school_fact_inputs_rollback CHECK (false)');
            DB::statement('ALTER TABLE gov_school_fact_backfills ADD CONSTRAINT gov_school_fact_backfills_rollback CHECK (false)');
            Schema::drop('gov_school_fact_backfills');
            Schema::drop('gov_school_fact_inputs');
        });
    }
};
