<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        DB::transaction(function (): void {
            // Fence legacy enumeration and trigger installation against every concurrent writer.
            DB::statement('LOCK TABLE mod_sanctions IN SHARE ROW EXCLUSIVE MODE');
            Schema::create('mod_sanction_source', function (Blueprint $table): void {
                $table->smallInteger('id')->primary();
                $table->uuid('epoch');
                $table->bigInteger('watermark')->default(0);
            });
            DB::table('mod_sanction_source')->insert(['id' => 1, 'epoch' => (string) Str::uuid(), 'watermark' => 0]);
            Schema::create('mod_sanction_changes', function (Blueprint $table): void {
                $table->bigInteger('position')->primary();
                $table->uuid('sanction_id');
                $table->uuid('user_id')->index();
                $table->uuid('school_id')->nullable();
                $table->string('kind', 20);
                $table->string('sanction_status', 10);
                $table->bigInteger('sanction_revision');
                $table->boolean('deleted')->default(false);
                $table->index(['school_id', 'sanction_id', 'position']);
            });
            Schema::create('mod_sanction_snapshots', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('source_epoch');
                $table->string('caller');
                $table->string('scope_type', 20);
                $table->uuid('scope_id')->nullable();
                $table->bigInteger('watermark');
                $table->timestampTz('expires_at');
            });
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION mod_sanction_capture_change() RETURNS trigger LANGUAGE plpgsql AS $body$
DECLARE
    fact mod_sanctions%ROWTYPE;
    next_position bigint;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'sanctions must be deleted individually to retain projection tombstones';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF (OLD.kind IN ('platform_ban', 'teaching_suspension') OR NEW.kind IN ('platform_ban', 'teaching_suspension'))
            AND ROW(NEW.id, NEW.user_id, NEW.school_id, NEW.kind)
                IS DISTINCT FROM ROW(OLD.id, OLD.user_id, OLD.school_id, OLD.kind) THEN
            RAISE EXCEPTION 'projection sanction identity is immutable; issue a new sanction';
        END IF;
        IF NEW.status IS NOT DISTINCT FROM OLD.status THEN
            RETURN NULL;
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN fact := OLD; ELSE fact := NEW; END IF;
    IF fact.kind NOT IN ('platform_ban', 'teaching_suspension') THEN RETURN NULL; END IF;

    -- This transactional row lock is held until commit. A later transaction cannot allocate
    -- or commit a higher position first. A rollback also rolls back the counter, with no gap.
    UPDATE mod_sanction_source SET watermark = watermark + 1 WHERE id = 1 RETURNING watermark INTO STRICT next_position;
    IF TG_OP = 'INSERT' AND EXISTS (SELECT 1 FROM mod_sanction_changes WHERE sanction_id = fact.id) THEN
        RAISE EXCEPTION 'a retained sanction identity cannot be reused';
    END IF;
    INSERT INTO mod_sanction_changes
        (position, sanction_id, user_id, school_id, kind, sanction_status, sanction_revision, deleted)
    VALUES (next_position, fact.id, fact.user_id, fact.school_id, fact.kind, fact.status,
        fact.revision + CASE WHEN TG_OP = 'DELETE' THEN 1 ELSE 0 END, TG_OP = 'DELETE');
    RETURN NULL;
END;
$body$;
INSERT INTO mod_sanction_changes
    (position, sanction_id, user_id, school_id, kind, sanction_status, sanction_revision, deleted)
SELECT row_number() OVER (ORDER BY id), id, user_id, school_id, kind, status, revision, false
FROM mod_sanctions WHERE kind IN ('platform_ban', 'teaching_suspension');
UPDATE mod_sanction_source SET watermark = (SELECT count(*) FROM mod_sanction_changes) WHERE id = 1;
CREATE TRIGGER mod_sanction_capture_change AFTER INSERT OR UPDATE OR DELETE ON mod_sanctions
    FOR EACH ROW EXECUTE FUNCTION mod_sanction_capture_change();
CREATE TRIGGER mod_sanction_capture_truncate BEFORE TRUNCATE ON mod_sanctions
    FOR EACH STATEMENT EXECUTE FUNCTION mod_sanction_capture_change();
SQL);
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        DB::unprepared('DROP TRIGGER mod_sanction_capture_change ON mod_sanctions; DROP TRIGGER mod_sanction_capture_truncate ON mod_sanctions; DROP FUNCTION mod_sanction_capture_change();');
        Schema::dropIfExists('mod_sanction_snapshots');
        Schema::dropIfExists('mod_sanction_changes');
        Schema::dropIfExists('mod_sanction_source');
    }
};
