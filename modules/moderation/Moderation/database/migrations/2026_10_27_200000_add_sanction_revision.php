<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Models\Sanction;
use Moderation\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        $table = (new Sanction)->getTable();
        Schema::table($table, function (Blueprint $table): void {
            // Existing rows start a persisted baseline; no historical transitions are inferred.
            $table->bigInteger('revision')->default(1);
        });
        DB::unprepared(<<<SQL
ALTER TABLE {$table} ADD CONSTRAINT mod_sanctions_revision_positive CHECK (revision > 0);
CREATE OR REPLACE FUNCTION mod_sanction_revision() RETURNS trigger LANGUAGE plpgsql AS \$body\$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.revision <> 1 THEN
            RAISE EXCEPTION 'sanction revision must start at one';
        END IF;
    ELSE
        IF NEW.revision IS DISTINCT FROM OLD.revision THEN
            RAISE EXCEPTION 'sanction revision is maintained by status transitions';
        END IF;
        IF NEW.status IS DISTINCT FROM OLD.status THEN
            NEW.revision := OLD.revision + 1;
        END IF;
    END IF;
    RETURN NEW;
END;
\$body\$;
CREATE TRIGGER mod_sanction_revision BEFORE INSERT OR UPDATE ON {$table}
    FOR EACH ROW EXECUTE FUNCTION mod_sanction_revision();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        $table = (new Sanction)->getTable();
        DB::unprepared("DROP TRIGGER mod_sanction_revision ON {$table}; DROP FUNCTION mod_sanction_revision(); ALTER TABLE {$table} DROP CONSTRAINT mod_sanctions_revision_positive;");
        Schema::table($table, fn (Blueprint $table) => $table->dropColumn('revision'));
    }
};
