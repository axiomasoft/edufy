<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\Mark;

return new class extends Migration
{
    public function up(): void
    {
        $statements = (new FinalizedStatement)->getTable();
        $entries = (new FinalizedStatementEntry)->getTable();
        Schema::create($statements, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Captured identifiers deliberately survive lawful source retention/erasure.
            $table->uuid('school_id')->index();
            $table->uuid('period_id');
            $table->string('kind', 10);
            $table->string('composition_version', 64);
            $table->string('request_hash', 64);
            $table->string('idempotency_key', 200);
            $table->unsignedInteger('entry_count');
            $table->uuid('finalized_by')->index();
            $table->timestampTz('finalized_at');
            $table->string('signature_ref')->nullable();
            $table->uuid('revises_statement_id')->nullable()->unique();
            $table->string('archive_kind', 30);
            $table->date('retention_anchor')->nullable();
            $table->timestampTz('retain_until')->nullable();
            $table->unique(['school_id', 'idempotency_key'], 'jrn_statements_idempotency');
        });
        Schema::table($statements, function (Blueprint $table) use ($statements): void {
            $table->foreign('revises_statement_id')->references('id')->on($statements)->restrictOnDelete();
        });
        Schema::create($entries, function (Blueprint $table) use ($statements): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->index();
            $table->foreignUuid('statement_id')->constrained(table: $statements)->restrictOnDelete();
            $table->uuid('student_id')->index();
            $table->uuid('class_subject_id');
            $table->uuid('captured_mark_id');
            $table->foreignUuid('mark_id')->nullable()->constrained(table: (new Mark)->getTable())->nullOnDelete();
            $table->string('value', 50);
            $table->uuid('scale_id');
            $table->unique(['statement_id', 'student_id', 'class_subject_id'], 'jrn_statement_composition');
        });
        DB::statement("ALTER TABLE {$statements} ADD CONSTRAINT jrn_statement_kind CHECK (kind IN ('term','year','exam')), ADD CONSTRAINT jrn_statement_count CHECK (entry_count > 0), ADD CONSTRAINT jrn_statement_retention CHECK (archive_kind IN ('journal','personal_file') AND ((retention_anchor IS NULL AND retain_until IS NULL) OR (retention_anchor IS NOT NULL AND retain_until >= retention_anchor + CASE archive_kind WHEN 'journal' THEN INTERVAL '5 years' ELSE INTERVAL '50 years' END)))");
        /** @var literal-string $sql */
        $sql = <<<SQL
CREATE OR REPLACE FUNCTION jrn_statement_immutable() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = '{$entries}' AND pg_trigger_depth() > 1
       AND (to_jsonb(NEW)->>'mark_id') IS NULL AND (to_jsonb(OLD)->>'mark_id') IS NOT NULL
       AND (to_jsonb(NEW) - 'mark_id') = (to_jsonb(OLD) - 'mark_id') THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' AND current_setting('edufy.statement_purge_id', true) = (CASE TG_TABLE_NAME WHEN '{$entries}' THEN to_jsonb(OLD)->>'statement_id' ELSE OLD.id::text END) THEN
        RETURN OLD;
    END IF;
    RAISE EXCEPTION 'Finalized statement is immutable';
END;
\$\$;
CREATE TRIGGER jrn_statement_immutable BEFORE UPDATE OR DELETE ON {$statements} FOR EACH ROW EXECUTE FUNCTION jrn_statement_immutable();
CREATE TRIGGER jrn_statement_entry_immutable BEFORE UPDATE OR DELETE ON {$entries} FOR EACH ROW EXECUTE FUNCTION jrn_statement_immutable();
CREATE OR REPLACE FUNCTION jrn_statement_composition_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
DECLARE header {$statements}%ROWTYPE;
BEGIN
    SELECT * INTO header FROM {$statements} WHERE id = NEW.statement_id FOR UPDATE;
    IF NEW.school_id <> header.school_id OR (SELECT COUNT(*) FROM {$entries} WHERE statement_id = header.id) >= header.entry_count THEN
        RAISE EXCEPTION 'Finalized statement composition is sealed';
    END IF;
    RETURN NEW;
END;
\$\$;
CREATE TRIGGER jrn_statement_composition_guard BEFORE INSERT ON {$entries} FOR EACH ROW EXECUTE FUNCTION jrn_statement_composition_guard();
CREATE OR REPLACE FUNCTION jrn_statement_complete() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF (SELECT COUNT(*) FROM {$entries} WHERE statement_id = NEW.id) <> NEW.entry_count THEN
        RAISE EXCEPTION 'Incomplete finalized statement';
    END IF;
    RETURN NEW;
END;
\$\$;
CREATE CONSTRAINT TRIGGER jrn_statement_complete AFTER INSERT ON {$statements} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION jrn_statement_complete();
SQL;
        DB::unprepared($sql);
    }

    public function down(): void
    {
        Schema::dropIfExists((new FinalizedStatementEntry)->getTable());
        Schema::dropIfExists((new FinalizedStatement)->getTable());
        DB::unprepared('DROP FUNCTION IF EXISTS jrn_statement_complete(), jrn_statement_composition_guard(), jrn_statement_immutable()');
    }
};
