<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::table((new KbEntry)->getTable(), function (Blueprint $table): void {
            $table->bigInteger('material_revision')->default(1);
            $table->uuid('published_basis_id')->nullable();
        });
        Schema::create((new KbPublicationBasis)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary(); // Also the durable request operation ID; never a verdict ID.
            $table->foreignUuid('entry_id')->constrained((new KbEntry)->getTable())->restrictOnDelete();
            $table->string('owner', 40)->default('content');
            $table->bigInteger('object_revision');
            $table->uuid('school_id')->nullable();
            $table->jsonb('request');
            $table->uuid('prescreen_id')->nullable(); // Observed request custody, including held; never an approval.
            $table->integer('request_verdict_revision')->nullable();
            $table->uuid('verdict_id')->nullable()->unique();
            $table->integer('policy_version')->nullable();
            $table->integer('verdict_revision')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->unique(['entry_id', 'object_revision']);
            $table->index(['owner', 'verdict_id', 'object_revision', 'school_id'], 'kb_publication_verdict_lookup');
        });
        Schema::table((new KbEntry)->getTable(), function (Blueprint $table): void {
            $table->foreign('published_basis_id')->references('id')->on((new KbPublicationBasis)->getTable())->restrictOnDelete();
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION kb_material_revision_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF ROW(NEW.topic_id, NEW.source_id, NEW.scope_type, NEW.scope_id, NEW.age_min, NEW.age_max, NEW.mode, NEW.content)
        IS DISTINCT FROM ROW(OLD.topic_id, OLD.source_id, OLD.scope_type, OLD.scope_id, OLD.age_min, OLD.age_max, OLD.mode, OLD.content) THEN
        IF OLD.status = 'published' THEN
            RAISE EXCEPTION 'Published KB material is immutable; publish a replacement entry' USING ERRCODE = '23514';
        END IF;
        NEW.material_revision := OLD.material_revision + 1;
        NEW.published_basis_id := NULL;
    ELSIF NEW.material_revision <> OLD.material_revision THEN
        RAISE EXCEPTION 'KB material revision is owner generated' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER kb_material_revision_guard BEFORE UPDATE ON kb_entries
    FOR EACH ROW EXECUTE FUNCTION kb_material_revision_guard();
CREATE OR REPLACE FUNCTION kb_publication_basis_custody() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'KB prescreen request custody cannot be deleted' USING ERRCODE = '23514';
    END IF;
    IF (to_jsonb(NEW) - ARRAY['prescreen_id','request_verdict_revision','verdict_id','policy_version','verdict_revision','accepted_at'])
        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['prescreen_id','request_verdict_revision','verdict_id','policy_version','verdict_revision','accepted_at'])
        OR (OLD.prescreen_id IS NOT NULL AND (NEW.prescreen_id IS DISTINCT FROM OLD.prescreen_id
            OR NEW.request_verdict_revision IS DISTINCT FROM OLD.request_verdict_revision))
        OR (OLD.verdict_id IS NOT NULL AND (NEW.verdict_id IS DISTINCT FROM OLD.verdict_id
            OR NEW.policy_version IS DISTINCT FROM OLD.policy_version
            OR NEW.verdict_revision IS NULL OR NEW.verdict_revision < OLD.verdict_revision
            OR NEW.accepted_at IS DISTINCT FROM OLD.accepted_at)) THEN
        RAISE EXCEPTION 'KB immutable basis or accepted verdict custody changed' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER kb_publication_basis_custody BEFORE UPDATE OR DELETE ON kb_publication_bases
    FOR EACH ROW EXECUTE FUNCTION kb_publication_basis_custody();
ALTER TABLE kb_publication_bases ADD CONSTRAINT kb_publication_basis_acceptance CHECK (
    owner = 'content' AND object_revision >= 1
    AND ((prescreen_id IS NULL AND request_verdict_revision IS NULL) OR (prescreen_id IS NOT NULL AND request_verdict_revision >= 1)) AND
    ((verdict_id IS NULL AND policy_version IS NULL AND verdict_revision IS NULL AND accepted_at IS NULL)
    OR (verdict_id IS NOT NULL AND prescreen_id IS NOT NULL AND verdict_id = prescreen_id
        AND policy_version >= 1 AND verdict_revision >= request_verdict_revision AND accepted_at IS NOT NULL))
);
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::transaction(function (): void {
            // DDL validates every tenant's pending/used custody before removing any guard.
            DB::statement('ALTER TABLE '.(new KbPublicationBasis)->getTable().' ADD CONSTRAINT kb_publication_basis_rollback_safe CHECK (false)');
            DB::unprepared('DROP TRIGGER kb_material_revision_guard ON kb_entries; DROP FUNCTION kb_material_revision_guard(); DROP FUNCTION kb_publication_basis_custody() CASCADE;');
            Schema::table((new KbEntry)->getTable(), function (Blueprint $table): void {
                $table->dropForeign(['published_basis_id']);
                $table->dropColumn(['published_basis_id', 'material_revision']);
            });
            Schema::drop((new KbPublicationBasis)->getTable());
        });
    }
};
