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
        Schema::create('gov_annual_runs', function (Blueprint $t): void {
            $t->uuid('generation_id')->primary();
            $t->foreign('generation_id')->references('id')->on('gov_projection_generations');
            $t->date('snapshot_date');
            $t->uuid('authority_epoch');
            $t->string('authority_cursor', 20);
            $t->uuid('base_generation_id')->nullable();
            $t->string('phase', 20)->default('manifest');
            $t->jsonb('manifest')->nullable();
            $t->jsonb('receipt')->nullable();
            $t->boolean('released')->default(false);
        });
        Schema::create('gov_annual_staging', function (Blueprint $t): void {
            $t->uuid('generation_id');
            $t->uuid('school_id');
            $t->jsonb('snapshot');
            $t->string('basis_digest', 71);
            $t->primary(['generation_id', 'school_id']);
            $t->foreign('generation_id')->references('generation_id')->on('gov_annual_runs');
        });
        Schema::create('gov_annual_members', function (Blueprint $t): void {
            $t->uuid('generation_id');
            $t->uuid('school_id');
            $t->uuid('snapshot_id');
            $t->string('basis_digest', 71);
            $t->primary(['generation_id', 'school_id']);
            $t->foreign('generation_id')->references('generation_id')->on('gov_annual_runs');
            $t->foreign('snapshot_id')->references('id')->on('gov_school_contingent_snapshots');
        });
        Schema::create('gov_annual_publications', function (Blueprint $t): void {
            $t->date('snapshot_date')->primary();
            $t->uuid('generation_id')->nullable();
            $t->foreign('generation_id')->references('generation_id')->on('gov_annual_runs');
        });
        // Legacy official rows and generations are deliberately not backfilled into a head.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gov_annual_custody() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog AS $$
DECLARE g record; r record;
BEGIN
    IF TG_OP = 'TRUNCATE' OR TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Annual publication custody cannot be removed'; END IF;
    IF TG_TABLE_NAME = 'gov_school_contingent_snapshots' THEN
        RAISE EXCEPTION 'Official annual rows are immutable; amendment requires owner resolution';
    END IF;
    IF TG_TABLE_NAME = 'gov_annual_publications' THEN
        IF TG_OP = 'INSERT' AND NEW.generation_id IS NULL THEN RETURN NEW; END IF;
        IF TG_OP <> 'UPDATE' OR NEW.snapshot_date IS DISTINCT FROM OLD.snapshot_date
            OR NEW.generation_id IS NOT DISTINCT FROM OLD.generation_id THEN RAISE EXCEPTION 'Invalid annual head transition'; END IF;
        SELECT * INTO r FROM government.gov_annual_runs WHERE generation_id = NEW.generation_id;
        SELECT * INTO g FROM government.gov_projection_generations WHERE id = NEW.generation_id;
        IF r.phase IS DISTINCT FROM 'published' OR r.receipt IS NULL OR g.status IS DISTINCT FROM 'complete'
            OR g.kind IS DISTINCT FROM 'annual_contingent' OR g.published_at IS NULL
            OR r.snapshot_date IS DISTINCT FROM NEW.snapshot_date OR r.base_generation_id IS DISTINCT FROM OLD.generation_id
            OR (SELECT count(*) FROM government.gov_annual_members WHERE generation_id = NEW.generation_id)
                IS DISTINCT FROM (r.manifest->>'scope_count')::bigint
            OR EXISTS (SELECT 1 FROM government.gov_annual_staging s LEFT JOIN government.gov_annual_members m
                ON m.generation_id=s.generation_id AND m.school_id=s.school_id AND m.basis_digest=s.basis_digest
                WHERE s.generation_id=NEW.generation_id AND m.snapshot_id IS NULL) THEN
            RAISE EXCEPTION 'Annual head requires a complete reconciled manifest';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM government.gov_jurisdiction_authority_epoch
            WHERE singleton AND epoch=r.authority_epoch AND cursor::text=r.authority_cursor) THEN
            RAISE EXCEPTION 'Annual authority cut is stale';
        END IF;
        RETURN NEW;
    END IF;
    SELECT * INTO g FROM government.gov_projection_generations WHERE id=NEW.generation_id FOR UPDATE;
    IF TG_TABLE_NAME = 'gov_annual_runs' THEN
        IF TG_OP = 'UPDATE' AND OLD.phase = 'published' THEN
            IF NEW.released AND NOT OLD.released AND (to_jsonb(NEW)-'released')=(to_jsonb(OLD)-'released') THEN RETURN NEW; END IF;
            RAISE EXCEPTION 'Published annual manifest is immutable';
        END IF;
    END IF;
    IF g.kind IS DISTINCT FROM 'annual_contingent' OR g.status IS DISTINCT FROM 'building'
        OR g.lease_expires_at IS NULL OR g.lease_expires_at <= clock_timestamp() THEN
        RAISE EXCEPTION 'Annual writes require a live generation lease';
    END IF;
    IF TG_TABLE_NAME = 'gov_annual_runs' THEN
        IF TG_OP = 'UPDATE' AND ((to_jsonb(NEW)-ARRAY['phase','manifest','receipt','released']) IS DISTINCT FROM
            (to_jsonb(OLD)-ARRAY['phase','manifest','receipt','released'])
            OR (OLD.manifest IS NOT NULL AND NEW.manifest IS DISTINCT FROM OLD.manifest)
            OR (OLD.receipt IS NOT NULL AND NEW.receipt IS DISTINCT FROM OLD.receipt)) THEN
            RAISE EXCEPTION 'Annual cut/manifest/receipt identity is immutable';
        END IF;
    ELSE
        IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Annual stage/membership is immutable'; END IF;
        SELECT * INTO r FROM government.gov_annual_runs WHERE generation_id=NEW.generation_id;
        IF TG_TABLE_NAME='gov_annual_staging' AND r.phase IS DISTINCT FROM 'staging' THEN RAISE EXCEPTION 'Annual staging is closed'; END IF;
        IF TG_TABLE_NAME='gov_annual_members' THEN
            IF r.phase IS DISTINCT FROM 'official' OR r.receipt IS NULL OR NOT EXISTS (
                SELECT 1 FROM government.gov_annual_staging s JOIN government.gov_school_contingent_snapshots o
                    ON o.id=NEW.snapshot_id AND o.school_id=NEW.school_id AND o.snapshot_date=r.snapshot_date
                WHERE s.generation_id=NEW.generation_id AND s.school_id=NEW.school_id AND s.basis_digest=NEW.basis_digest
            ) THEN RAISE EXCEPTION 'Annual membership requires reconciled staging and matching official identity'; END IF;
        END IF;
    END IF;
    RETURN NEW;
END $$;
SQL);
        foreach (['gov_annual_runs', 'gov_annual_staging', 'gov_annual_members', 'gov_annual_publications'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_custody BEFORE INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION gov_annual_custody();
                CREATE TRIGGER {$table}_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION gov_annual_custody();
                ALTER TABLE {$table} ENABLE ALWAYS TRIGGER {$table}_custody;
                ALTER TABLE {$table} ENABLE ALWAYS TRIGGER {$table}_truncate;");
        }
        DB::unprepared('CREATE TRIGGER gov_annual_official_immutable BEFORE UPDATE OR DELETE ON gov_school_contingent_snapshots FOR EACH ROW EXECUTE FUNCTION gov_annual_custody();
            CREATE TRIGGER gov_annual_official_truncate BEFORE TRUNCATE ON gov_school_contingent_snapshots FOR EACH STATEMENT EXECUTE FUNCTION gov_annual_custody();
            ALTER TABLE gov_school_contingent_snapshots ENABLE ALWAYS TRIGGER gov_annual_official_immutable;
            ALTER TABLE gov_school_contingent_snapshots ENABLE ALWAYS TRIGGER gov_annual_official_truncate;');
    }

    public function down(): void
    {
        DB::statement('LOCK TABLE gov_annual_runs, gov_annual_staging, gov_annual_members, gov_annual_publications IN ACCESS EXCLUSIVE MODE');
        if (DB::table('gov_annual_runs')->exists()) {
            throw new LogicException('Cannot remove used annual publication custody.');
        }
        DB::unprepared('DROP TRIGGER gov_annual_official_immutable ON gov_school_contingent_snapshots;
            DROP TRIGGER gov_annual_official_truncate ON gov_school_contingent_snapshots;');
        foreach (['gov_annual_publications', 'gov_annual_members', 'gov_annual_staging', 'gov_annual_runs'] as $table) {
            Schema::drop($table);
        }
        DB::unprepared('DROP FUNCTION gov_annual_custody()');
    }
};
