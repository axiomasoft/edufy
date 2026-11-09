<?php

declare(strict_types=1);

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovProjectionPublication;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $generations = (new GovProjectionGeneration)->getTable();
        $publications = (new GovProjectionPublication)->getTable();
        $stats = (new GovMinistrySchoolStatsDaily)->getTable();
        $schema = DB::selectOne('SELECT current_schema() AS name')->name;
        $generationRelation = '"'.str_replace('"', '""', $schema).'"."'.$generations.'"';
        Schema::table($generations, function (Blueprint $table): void {
            $table->string('publication_mode', 40)->nullable();
            $table->uuid('base_generation_id')->nullable();
            $table->uuid('scope_school_id')->nullable();
            $table->timestampTz('published_at')->nullable();
        });
        Schema::create($publications, function (Blueprint $table): void {
            $table->string('kind', 40)->primary();
            $table->uuid('generation_id')->nullable();
        });
        // Never infer a verified snapshot from pre-protocol complete/legacy rows.
        DB::table($publications)->insert(['kind' => 'daily_stats', 'generation_id' => null]);
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION gov_daily_preserve_generation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.published_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Published daily generation is immutable';
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER gov_daily_generation_immutable BEFORE UPDATE OR DELETE ON {$generations}
                FOR EACH ROW EXECUTE FUNCTION gov_daily_preserve_generation();

            CREATE OR REPLACE FUNCTION gov_daily_preserve_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE accepted timestamptz;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    SELECT published_at INTO accepted FROM {$generationRelation} WHERE id = OLD.generation_id FOR SHARE;
                    IF accepted IS NOT NULL THEN RAISE EXCEPTION 'Published daily rows are immutable'; END IF;
                END IF;
                IF TG_OP <> 'DELETE' THEN
                    SELECT published_at INTO accepted FROM {$generationRelation} WHERE id = NEW.generation_id FOR SHARE;
                    IF accepted IS NOT NULL THEN RAISE EXCEPTION 'Published daily rows are immutable'; END IF;
                    RETURN NEW;
                END IF;
                RETURN OLD;
            END $$;
            CREATE TRIGGER gov_daily_rows_immutable BEFORE INSERT OR UPDATE OR DELETE ON {$stats}
                FOR EACH ROW EXECUTE FUNCTION gov_daily_preserve_rows();

            CREATE OR REPLACE FUNCTION gov_daily_advance_publication() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE candidate record;
            BEGIN
                IF TG_OP <> 'UPDATE' THEN RAISE EXCEPTION 'Daily publication custody cannot be removed or recreated'; END IF;
                SELECT * INTO candidate FROM {$generationRelation} WHERE id = NEW.generation_id;
                IF NEW.kind <> OLD.kind OR NEW.kind <> 'daily_stats' OR candidate.id IS NULL
                    OR candidate.kind <> NEW.kind OR candidate.status <> 'complete' OR candidate.published_at IS NULL
                    OR candidate.publication_mode IS NULL OR candidate.publication_mode NOT IN ('replace_window', 'replace_school_window')
                    OR candidate.base_generation_id IS DISTINCT FROM OLD.generation_id
                    OR NEW.generation_id IS NOT DISTINCT FROM OLD.generation_id THEN
                    RAISE EXCEPTION 'Daily publication must advance from its accepted parent';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER gov_daily_publication_advance BEFORE INSERT OR UPDATE OR DELETE ON {$publications}
                FOR EACH ROW EXECUTE FUNCTION gov_daily_advance_publication();
            SQL);
    }

    public function down(): void
    {
        $generations = (new GovProjectionGeneration)->getTable();
        $publications = (new GovProjectionPublication)->getTable();
        $stats = (new GovMinistrySchoolStatsDaily)->getTable();
        DB::statement("LOCK TABLE {$generations}, {$publications} IN ACCESS EXCLUSIVE MODE");
        if (DB::table($publications)->whereNotNull('generation_id')->exists()
            || DB::table($generations)->whereNotNull('publication_mode')->exists()
            || DB::table($generations)->where('kind', 'daily_stats')->whereIn('status', ['pending', 'building'])->exists()) {
            throw new LogicException('Cannot remove pending or published daily snapshots. Retain generation custody.');
        }
        DB::unprepared(<<<SQL
            DROP TRIGGER gov_daily_publication_advance ON {$publications};
            DROP FUNCTION gov_daily_advance_publication();
            DROP TRIGGER gov_daily_rows_immutable ON {$stats};
            DROP FUNCTION gov_daily_preserve_rows();
            DROP TRIGGER gov_daily_generation_immutable ON {$generations};
            DROP FUNCTION gov_daily_preserve_generation();
            SQL);
        Schema::dropIfExists($publications);
        Schema::table($generations, function (Blueprint $table): void {
            $table->dropColumn(['publication_mode', 'base_generation_id', 'scope_school_id', 'published_at']);
        });
    }
};
