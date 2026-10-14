<?php

declare(strict_types=1);

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C2.2: durable rebuild intents with checkpoints. Daily stats rows belong to a generation and become visible only when
 * their generation is marked complete in one statement (the switch); for each school/date readers take the row of the
 * newest complete generation. Legacy rows have a null generation and rank below every generation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new GovProjectionGeneration)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 40);
            $table->string('status', 16);
            $table->date('window_from');
            $table->date('window_to');
            $table->timestampTz('high_water_mark');
            $table->jsonb('checkpoint')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 200)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
            $table->index(['kind', 'status']);
        });
        $generations = (new GovProjectionGeneration)->getTable();
        DB::statement("CREATE UNIQUE INDEX gov_projection_generations_one_building ON {$generations} (kind) WHERE status = 'building'");

        $stats = (new GovMinistrySchoolStatsDaily)->getTable();
        Schema::table($stats, function (Blueprint $table): void {
            $table->uuid('generation_id')->nullable()->index();
            $table->dropUnique(['ministry_id', 'school_id', 'date']);
        });
        DB::statement("CREATE UNIQUE INDEX gov_stats_daily_generation_unique ON {$stats} (COALESCE(generation_id, '00000000-0000-0000-0000-000000000000'::uuid), ministry_id, school_id, date)");
    }

    public function down(): void
    {
        $stats = (new GovMinistrySchoolStatsDaily)->getTable();
        DB::statement('DROP INDEX IF EXISTS gov_stats_daily_generation_unique');
        DB::table($stats)->whereNotNull('generation_id')->delete();
        Schema::table($stats, function (Blueprint $table): void {
            $table->dropColumn('generation_id');
            $table->unique(['ministry_id', 'school_id', 'date']);
        });
        Schema::dropIfExists((new GovProjectionGeneration)->getTable());
    }
};
