<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublicationPreparation;
use ContentStudio\Domain\Content\Models\CntQaReview;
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
        Schema::create((new CntModulePublicationPreparation)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained((new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('material_basis_id')->unique()->constrained((new CntModuleMaterialBasis)->getTable())->restrictOnDelete();
            $table->foreignUuid('source_qa_id')->constrained((new CntQaReview)->getTable())->restrictOnDelete();
            $table->uuid('school_id')->nullable()->index();
        });
        Schema::create((new CntModulePrescreenRequest)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained((new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('material_basis_id')->constrained((new CntModuleMaterialBasis)->getTable())->restrictOnDelete();
            $table->foreignUuid('preparation_id')->constrained((new CntModulePublicationPreparation)->getTable())->restrictOnDelete();
            $table->foreignUuid('qa_id')->constrained((new CntQaReview)->getTable())->restrictOnDelete();
            $table->uuid('school_id')->nullable()->index();
            $table->jsonb('request');
            $table->unique(['material_basis_id', 'qa_id'], 'cnt_module_request_qa_unique');
        });
        Schema::create((new CntModulePrescreenObservation)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained((new CntModulePrescreenRequest)->getTable())->restrictOnDelete();
            $table->uuid('school_id')->nullable()->index();
            $table->uuid('operation_id');
            $table->string('kind', 20);
            $table->jsonb('result');
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE cnt_module_prescreen_observations ADD COLUMN sequence bigint GENERATED ALWAYS AS IDENTITY;
CREATE UNIQUE INDEX cnt_module_observation_sequence_unique ON cnt_module_prescreen_observations(sequence);
CREATE OR REPLACE FUNCTION cnt_module_prescreen_body(bid uuid, scope_school uuid) RETURNS text LANGUAGE sql STABLE AS $$
SELECT jsonb_build_object('material', material, 'policy', policy, 'school_id', school_id)::text
FROM cnt_module_material_bases WHERE id = bid AND school_id IS NOT DISTINCT FROM scope_school
$$;
CREATE OR REPLACE FUNCTION cnt_module_publication_custody() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    b cnt_module_material_bases;
    q cnt_qa_reviews;
    r cnt_module_prescreen_requests;
    expected jsonb;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Module publication custody is append-only' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'cnt_module_prescreen_observations' THEN
        SELECT * INTO r FROM cnt_module_prescreen_requests WHERE id = NEW.request_id;
        IF NOT FOUND OR NEW.school_id IS DISTINCT FROM r.school_id OR NEW.kind NOT IN ('intent','response','status','error','accepted') THEN
            RAISE EXCEPTION 'Module observation binding mismatch' USING ERRCODE = '23514';
        END IF;
        IF NEW.kind = 'accepted' AND NOT cnt_module_qa_current(r.qa_id) THEN
            RAISE EXCEPTION 'Module acceptance requires current QA' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    SELECT * INTO b FROM cnt_module_material_bases WHERE id = NEW.material_basis_id;
    PERFORM 1 FROM cnt_modules WHERE id = NEW.module_id AND material_revision = b.material_revision AND status = 'qa_pending' FOR UPDATE;
    IF NOT FOUND OR b.module_id IS DISTINCT FROM NEW.module_id OR b.school_id IS DISTINCT FROM NEW.school_id
        OR jsonb_build_object('material', b.material, 'policy', b.policy) IS DISTINCT FROM cnt_module_material_snapshot(NEW.module_id) THEN
        RAISE EXCEPTION 'Module publication material binding mismatch' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'cnt_module_publication_preparations' THEN
        SELECT * INTO q FROM cnt_qa_reviews WHERE id = NEW.source_qa_id;
        IF q.module_id IS DISTINCT FROM NEW.module_id OR q.material_basis_id IS NULL OR q.verdict <> 'approved' OR NOT q.consistency_ok
            OR b.material->'module'->'production_manifest' IS NULL OR b.material->'module'->'production_manifest' = 'null' THEN
            RAISE EXCEPTION 'Module manifest requires bound source QA' USING ERRCODE = '23514';
        END IF;
    ELSE
        SELECT * INTO q FROM cnt_qa_reviews WHERE id = NEW.qa_id;
        expected := jsonb_build_object('material', b.material, 'policy', b.policy, 'school_id', b.school_id);
        IF q.material_basis_id IS DISTINCT FROM b.id OR NOT cnt_module_qa_current(q.id)
            OR NOT EXISTS (SELECT 1 FROM cnt_module_publication_preparations p WHERE p.id = NEW.preparation_id AND p.material_basis_id = b.id AND p.module_id = b.module_id)
            OR NEW.request->>'owner' IS DISTINCT FROM 'content' OR NEW.request->>'object_type' IS DISTINCT FROM 'cnt_module'
            OR NEW.request->>'object_id' IS DISTINCT FROM b.module_id::text
            OR (NEW.request->>'object_revision')::bigint IS DISTINCT FROM b.material_revision
            OR NEW.request->>'school_id' IS DISTINCT FROM b.school_id::text
            OR (NEW.request->'snapshot'->>'body')::jsonb IS DISTINCT FROM expected
            OR NEW.request->>'content_hash' IS DISTINCT FROM encode(sha256(convert_to(NEW.request->'snapshot'->>'body', 'UTF8')), 'hex') THEN
            RAISE EXCEPTION 'Module prescreen requires exact current material and QA' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_publication_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_publication_preparations FOR EACH ROW EXECUTE FUNCTION cnt_module_publication_custody();
CREATE TRIGGER cnt_module_publication_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_prescreen_requests FOR EACH ROW EXECUTE FUNCTION cnt_module_publication_custody();
CREATE TRIGGER cnt_module_publication_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_prescreen_observations FOR EACH ROW EXECUTE FUNCTION cnt_module_publication_custody();
SQL);
        // A class's school is prepared through School outside SQL. SQL retains that exact scope;
        // it never looks up School rows or silently substitutes platform scope.
        DB::unprepared($this->basisGuard(classScope: true));
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::transaction(function (): void {
            foreach ([new CntModulePrescreenObservation, new CntModulePrescreenRequest, new CntModulePublicationPreparation] as $model) {
                DB::statement('ALTER TABLE '.$model->getTable().' ADD CONSTRAINT cnt_module_publication_rollback_safe CHECK (false)');
            }
            DB::unprepared('DROP FUNCTION cnt_module_publication_custody() CASCADE');
            DB::unprepared('DROP FUNCTION cnt_module_prescreen_body(uuid, uuid)');
            Schema::drop((new CntModulePrescreenObservation)->getTable());
            Schema::drop((new CntModulePrescreenRequest)->getTable());
            Schema::drop((new CntModulePublicationPreparation)->getTable());
            DB::unprepared($this->basisGuard(classScope: false));
        });
    }

    private function basisGuard(bool $classScope): string
    {
        $school = $classScope
            ? "CASE WHEN NEW.policy->>'scope_type' = 'org_schools' THEN (NEW.policy->>'scope_id')::uuid WHEN NEW.policy->>'scope_type' = 'org_classes' THEN NEW.school_id ELSE NULL END"
            : "CASE WHEN NEW.policy->>'scope_type' = 'org_schools' THEN (NEW.policy->>'scope_id')::uuid ELSE NULL END";

        return <<<SQL
CREATE OR REPLACE FUNCTION cnt_module_basis_custody() RETURNS trigger LANGUAGE plpgsql AS \$\$
DECLARE snap jsonb; rev bigint;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Module material basis custody is immutable' USING ERRCODE = '23514';
    END IF;
    SELECT material_revision INTO rev FROM cnt_modules WHERE id = NEW.module_id FOR UPDATE;
    IF NEW.material_revision IS DISTINCT FROM rev THEN
        RAISE EXCEPTION 'Module material basis is stale' USING ERRCODE = '23514';
    END IF;
    snap := cnt_module_material_snapshot(NEW.module_id);
    IF snap IS NULL THEN
        RAISE EXCEPTION 'Module material is incomplete' USING ERRCODE = '23514';
    END IF;
    NEW.material := snap->'material'; NEW.policy := snap->'policy';
    NEW.content_hash := encode(sha256(convert_to(NEW.material::text, 'UTF8')), 'hex');
    NEW.policy_hash := encode(sha256(convert_to(NEW.policy::text, 'UTF8')), 'hex');
    NEW.school_id := {$school};
    RETURN NEW;
END \$\$;
SQL;
    }
};
