<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntModulePrescreenBinding;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublication;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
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
        Schema::create((new CntModulePrescreenBinding)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained((new CntModulePrescreenRequest)->getTable())->restrictOnDelete();
            $table->foreignUuid('response_id')->unique()->constrained((new CntModulePrescreenObservation)->getTable())->restrictOnDelete();
            $table->uuid('school_id')->nullable()->index();
        });
        Schema::create((new CntModulePublication)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->unique()->constrained((new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('accepted_id')->unique()->constrained((new CntModulePrescreenObservation)->getTable())->restrictOnDelete();
            $table->uuid('school_id')->nullable()->index();
        });
        Schema::create((new CntModuleRevisionWithdrawal)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('material_basis_id')->unique()->constrained((new CntModuleMaterialBasis)->getTable())->restrictOnDelete();
            $table->foreignUuid('accepted_id')->constrained((new CntModulePrescreenObservation)->getTable())->restrictOnDelete();
            $table->uuid('event_id');
            $table->uuid('school_id')->nullable()->index();
            $table->string('effect', 40);
            $table->timestampTz('created_at');
        });
        DB::unprepared(<<<'SQL'
-- Current allowed response accepted under exact local material/QA custody. No publication grant.
CREATE OR REPLACE FUNCTION cnt_module_response_bound(oid uuid) RETURNS boolean LANGUAGE sql STABLE AS $$
SELECT EXISTS (
    SELECT 1 FROM cnt_module_prescreen_bindings seal JOIN cnt_module_prescreen_observations response ON response.id = seal.response_id
    JOIN cnt_module_prescreen_requests r ON r.id = seal.request_id
    JOIN cnt_module_material_bases b ON b.id = r.material_basis_id JOIN cnt_qa_reviews q ON q.id = r.qa_id
    WHERE response.id = oid AND response.kind = 'response' AND response.request_id = r.id
      AND response.school_id IS NOT DISTINCT FROM r.school_id AND seal.school_id IS NOT DISTINCT FROM r.school_id
      AND r.module_id = b.module_id AND r.school_id IS NOT DISTINCT FROM b.school_id
      AND q.module_id = r.module_id AND q.material_basis_id = b.id AND q.verdict = 'approved' AND q.consistency_ok
      AND r.request->>'owner' = 'content' AND r.request->>'object_type' = 'cnt_module'
      AND r.request->>'object_id' = b.module_id::text AND r.request->>'object_revision' = b.material_revision::text
      AND r.request->>'school_id' IS NOT DISTINCT FROM b.school_id::text
      AND r.request->>'content_hash' = encode(sha256(convert_to(r.request->'snapshot'->>'body', 'UTF8')), 'hex')
      AND (r.request->'snapshot'->>'body')::jsonb = jsonb_build_object('material', b.material, 'policy', b.policy, 'school_id', b.school_id)
      AND response.result @> '{"status":"active","current":true,"complete":true,"verdict":"allowed"}'::jsonb
      AND response.result->>'object_revision' = b.material_revision::text
      AND response.result->>'prescreen_id' ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
      AND (response.result->>'policy_version')::bigint > 0 AND (response.result->>'revision')::bigint > 0
      AND (NOT response.result ? 'content_out' OR response.result->>'content_out' = r.request->'snapshot'->>'body')
)
$$;
CREATE OR REPLACE FUNCTION cnt_module_response_custody() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r cnt_module_prescreen_requests;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Accepted module prescreen binding is immutable' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO r FROM cnt_module_prescreen_requests WHERE id = NEW.request_id;
    PERFORM 1 FROM cnt_modules WHERE id = r.module_id AND status = 'qa_pending' FOR UPDATE;
    IF NOT FOUND OR r.school_id IS DISTINCT FROM NEW.school_id OR NOT cnt_module_qa_current(r.qa_id)
       OR EXISTS (SELECT 1 FROM cnt_module_revision_withdrawals WHERE material_basis_id = r.material_basis_id) THEN
        RAISE EXCEPTION 'Module prescreen binding requires current non-withdrawn QA' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_response_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_prescreen_bindings FOR EACH ROW EXECUTE FUNCTION cnt_module_response_custody();
CREATE OR REPLACE FUNCTION cnt_module_response_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT cnt_module_response_bound(NEW.response_id) THEN
        RAISE EXCEPTION 'Module prescreen binding requires an exact current allowed response' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_response_binding_guard AFTER INSERT ON cnt_module_prescreen_bindings FOR EACH ROW EXECUTE FUNCTION cnt_module_response_binding_guard();
-- The frozen revoke contains no object ID: neither a response alone nor a pointer is authority.
CREATE OR REPLACE FUNCTION cnt_module_accepted(oid uuid) RETURNS boolean LANGUAGE sql STABLE AS $$
SELECT EXISTS (
    SELECT 1 FROM cnt_module_prescreen_observations a
    JOIN cnt_module_prescreen_requests r ON r.id = a.request_id
    JOIN cnt_module_material_bases b ON b.id = r.material_basis_id
    JOIN cnt_qa_reviews q ON q.id = r.qa_id
    JOIN cnt_module_prescreen_observations response ON response.id::text = a.result->>'response_id'
    JOIN cnt_module_prescreen_observations status ON status.id::text = a.result->>'status_id'
    WHERE a.id = oid AND a.kind = 'accepted' AND r.module_id = b.module_id
      AND a.school_id IS NOT DISTINCT FROM r.school_id AND r.school_id IS NOT DISTINCT FROM b.school_id
      AND q.material_basis_id = b.id AND q.module_id = b.module_id AND q.verdict = 'approved' AND q.consistency_ok
      AND r.request->>'owner' = 'content' AND r.request->>'object_type' = 'cnt_module'
      AND r.request->>'object_id' = b.module_id::text AND r.request->>'object_revision' = b.material_revision::text
      AND r.request->>'school_id' IS NOT DISTINCT FROM b.school_id::text
      AND r.request->>'content_hash' = encode(sha256(convert_to(r.request->'snapshot'->>'body', 'UTF8')), 'hex')
      AND (r.request->'snapshot'->>'body')::jsonb = jsonb_build_object('material', b.material, 'policy', b.policy, 'school_id', b.school_id)
      AND response.request_id = r.id AND status.request_id = r.id
      AND response.school_id IS NOT DISTINCT FROM r.school_id AND status.school_id IS NOT DISTINCT FROM r.school_id
      AND response.kind = 'response' AND status.kind = 'status'
      AND response.operation_id = status.operation_id AND a.operation_id = status.operation_id
      AND response.sequence < status.sequence AND status.sequence < a.sequence
      AND a.result->'verdict' = status.result AND NOT status.result ? 'content_out'
      AND (NOT response.result ? 'content_out' OR response.result->>'content_out' = r.request->'snapshot'->>'body')
      AND response.result - 'content_out' = status.result
      AND status.result @> '{"status":"active","current":true,"complete":true,"verdict":"allowed"}'::jsonb
      AND status.result->>'object_revision' = b.material_revision::text
      AND status.result->>'prescreen_id' ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
      AND (status.result->>'policy_version')::bigint > 0 AND (status.result->>'revision')::bigint > 0
)
$$;
CREATE OR REPLACE FUNCTION cnt_module_publication_current(mid uuid, sid uuid, oid uuid DEFAULT NULL) RETURNS boolean LANGUAGE sql STABLE AS $$
SELECT EXISTS (
    SELECT 1 FROM cnt_modules m JOIN cnt_module_publications p ON p.module_id = m.id
    JOIN cnt_module_prescreen_observations a ON a.id = p.accepted_id
    JOIN cnt_module_prescreen_requests r ON r.id = a.request_id
    JOIN cnt_module_material_bases b ON b.id = r.material_basis_id
    WHERE m.id = mid AND m.status = 'published' AND r.module_id = m.id
      AND (oid IS NULL OR p.accepted_id = oid)
      AND p.school_id IS NOT DISTINCT FROM sid AND r.school_id IS NOT DISTINCT FROM sid
      AND cnt_module_accepted(a.id) AND b.material_revision = m.material_revision
      AND jsonb_build_object('material', b.material, 'policy', b.policy) = cnt_module_material_snapshot(m.id)
      AND NOT EXISTS (SELECT 1 FROM cnt_module_revision_withdrawals w WHERE w.material_basis_id = b.id)
)
$$;
CREATE OR REPLACE FUNCTION cnt_module_withdrawal_custody() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r cnt_module_prescreen_requests;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Module withdrawal custody is immutable' USING ERRCODE = '23514';
    END IF;
    SELECT req.* INTO r FROM cnt_module_prescreen_requests req JOIN cnt_module_prescreen_observations a ON a.request_id = req.id WHERE a.id = NEW.accepted_id;
    PERFORM 1 FROM cnt_modules WHERE id = r.module_id FOR UPDATE;
    IF (NOT cnt_module_accepted(NEW.accepted_id) AND NOT cnt_module_response_bound(NEW.accepted_id)) OR r.material_basis_id IS DISTINCT FROM NEW.material_basis_id
       OR r.school_id IS DISTINCT FROM NEW.school_id OR NEW.effect NOT IN ('withdrawn','publication_blocked','retained_current') THEN
        RAISE EXCEPTION 'Module withdrawal requires exact accepted custody' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_withdrawal_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_revision_withdrawals FOR EACH ROW EXECUTE FUNCTION cnt_module_withdrawal_custody();
CREATE OR REPLACE FUNCTION cnt_module_pointer_custody() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r cnt_module_prescreen_requests;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Module publication pointer cannot be deleted' USING ERRCODE = '23514';
    END IF;
    PERFORM 1 FROM cnt_modules WHERE id = NEW.module_id AND status = 'qa_pending' FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Module pointer requires publication lock and pending material' USING ERRCODE = '23514';
    END IF;
    SELECT req.* INTO r FROM cnt_module_prescreen_requests req JOIN cnt_module_prescreen_observations a ON a.request_id = req.id WHERE a.id = NEW.accepted_id;
    IF NOT cnt_module_accepted(NEW.accepted_id) OR NOT cnt_module_qa_current(r.qa_id)
       OR r.module_id IS DISTINCT FROM NEW.module_id OR r.school_id IS DISTINCT FROM NEW.school_id
       OR (TG_OP = 'UPDATE' AND (OLD.id <> NEW.id OR OLD.module_id <> NEW.module_id))
       OR EXISTS (SELECT 1 FROM cnt_module_revision_withdrawals WHERE material_basis_id = r.material_basis_id) THEN
        RAISE EXCEPTION 'Invalid or withdrawn module publication pointer' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_pointer_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_publications FOR EACH ROW EXECUTE FUNCTION cnt_module_pointer_custody();
CREATE OR REPLACE FUNCTION cnt_module_late_allow_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r cnt_module_prescreen_requests;
BEGIN
    IF NEW.kind = 'accepted' THEN
        SELECT * INTO r FROM cnt_module_prescreen_requests WHERE id = NEW.request_id;
        PERFORM 1 FROM cnt_modules WHERE id = r.module_id FOR UPDATE;
        IF NOT cnt_module_accepted(NEW.id) OR EXISTS (SELECT 1 FROM cnt_module_revision_withdrawals WHERE material_basis_id = r.material_basis_id) THEN
            RAISE EXCEPTION 'Invalid or withdrawn module acceptance' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_late_allow_guard AFTER INSERT ON cnt_module_prescreen_observations FOR EACH ROW EXECUTE FUNCTION cnt_module_late_allow_guard();
CREATE OR REPLACE FUNCTION cnt_module_withdrawn_publication_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    -- Historical unbound rows remain quarantine; never manufacture a publication binding.
    IF NEW.status = 'published' AND EXISTS (
        SELECT 1 FROM cnt_module_publications p JOIN cnt_module_prescreen_observations a ON a.id = p.accepted_id
        JOIN cnt_module_prescreen_requests r ON r.id = a.request_id
        WHERE p.module_id = NEW.id AND EXISTS (SELECT 1 FROM cnt_module_revision_withdrawals w WHERE w.material_basis_id = r.material_basis_id)
    ) THEN
        RAISE EXCEPTION 'Withdrawn module revision cannot be republished' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_withdrawn_publication_guard BEFORE INSERT OR UPDATE ON cnt_modules FOR EACH ROW EXECUTE FUNCTION cnt_module_withdrawn_publication_guard();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::transaction(function (): void {
            foreach ([new CntModuleRevisionWithdrawal, new CntModulePublication, new CntModulePrescreenBinding] as $model) {
                DB::statement('ALTER TABLE '.$model->getTable().' ADD CONSTRAINT cnt_module_withdrawal_rollback_safe CHECK (false)');
            }
            DB::unprepared('DROP FUNCTION cnt_module_withdrawn_publication_guard() CASCADE; DROP FUNCTION cnt_module_late_allow_guard() CASCADE; DROP FUNCTION cnt_module_pointer_custody() CASCADE; DROP FUNCTION cnt_module_withdrawal_custody() CASCADE; DROP FUNCTION cnt_module_publication_current(uuid, uuid, uuid); DROP FUNCTION cnt_module_accepted(uuid); DROP FUNCTION cnt_module_response_binding_guard() CASCADE; DROP FUNCTION cnt_module_response_custody() CASCADE; DROP FUNCTION cnt_module_response_bound(uuid);');
            Schema::drop((new CntModuleRevisionWithdrawal)->getTable());
            Schema::drop((new CntModulePublication)->getTable());
            Schema::drop((new CntModulePrescreenBinding)->getTable());
        });
    }
};
