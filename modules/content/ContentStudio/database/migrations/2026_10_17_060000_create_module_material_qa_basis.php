<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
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
        Schema::table((new CntModule)->getTable(), function (Blueprint $table): void {
            $table->bigInteger('material_revision')->default(1);
        });
        Schema::create((new CntModuleMaterialBasis)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained((new CntModule)->getTable())->restrictOnDelete();
            $table->bigInteger('material_revision');
            $table->uuid('school_id')->nullable()->index();
            $table->jsonb('material');
            $table->char('content_hash', 64);
            $table->jsonb('policy');
            $table->char('policy_hash', 64);
            $table->unique(['module_id', 'material_revision'], 'cnt_module_basis_revision_unique');
        });
        Schema::table((new CntQaReview)->getTable(), function (Blueprint $table): void {
            $table->dropUnique(['module_id']);
            $table->foreignUuid('material_basis_id')->nullable()->constrained((new CntModuleMaterialBasis)->getTable())->restrictOnDelete();
            $table->index('module_id');
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE cnt_qa_reviews ADD COLUMN decision_sequence bigint GENERATED ALWAYS AS IDENTITY;
CREATE UNIQUE INDEX cnt_qa_legacy_module_unique ON cnt_qa_reviews(module_id) WHERE material_basis_id IS NULL;
CREATE UNIQUE INDEX cnt_qa_decision_sequence_unique ON cnt_qa_reviews(decision_sequence);
CREATE OR REPLACE FUNCTION cnt_module_material_snapshot(mid uuid) RETURNS jsonb LANGUAGE sql STABLE AS $$
SELECT jsonb_build_object(
    'material', jsonb_build_object(
        'module', to_jsonb(m) - ARRAY['material_revision','status','created_at','updated_at'],
        'course', to_jsonb(c) - ARRAY['status','created_at','updated_at'],
        'entry', to_jsonb(e) - ARRAY['status','version','published_basis_id','moderated_by','moderated_at','created_at','updated_at'],
        'scripts', coalesce((SELECT jsonb_agg(to_jsonb(s) - ARRAY['created_at','updated_at'] ORDER BY s.id) FROM cnt_scripts s WHERE s.module_id = mid), '[]'),
        'storyboards', coalesce((SELECT jsonb_agg(to_jsonb(b) - ARRAY['created_at','updated_at'] ORDER BY b.id) FROM vid_storyboards b WHERE b.module_id = mid), '[]'),
        'scenes', coalesce((SELECT jsonb_agg(to_jsonb(v) - ARRAY['created_at','updated_at'] ORDER BY v.id) FROM vid_scenes v JOIN vid_storyboards b ON b.id = v.storyboard_id WHERE b.module_id = mid), '[]'),
        'assets', coalesce((SELECT jsonb_agg(to_jsonb(a) - ARRAY['created_at','updated_at'] ORDER BY a.id) FROM vid_assets a WHERE a.module_id = mid), '[]'),
        'jobs', coalesce((SELECT jsonb_agg(to_jsonb(j) - ARRAY['updated_at'] ORDER BY j.id) FROM vid_generation_jobs j WHERE j.module_id = mid), '[]')
    ),
    'policy', jsonb_build_object(
        'binding_schema', 1,
        'source', to_jsonb(src) - ARRAY['created_at','updated_at'],
        'style', to_jsonb(sp) - ARRAY['created_at','updated_at'],
        'templates', coalesce((SELECT jsonb_agg(to_jsonb(t) - ARRAY['created_at','updated_at'] ORDER BY t.id) FROM cnt_templates t WHERE t.id IN (SELECT s.template_id FROM cnt_scripts s WHERE s.module_id = mid)), '[]'),
        'scope_type', e.scope_type, 'scope_id', e.scope_id,
        'age_rating', m.age_rating, 'age_rating_basis', m.age_rating_basis
    )
)
FROM cnt_modules m JOIN cnt_courses c ON c.id = m.course_id JOIN kb_entries e ON e.id = c.kb_entry_id
JOIN kb_sources src ON src.id = e.source_id JOIN cnt_style_profiles sp ON sp.id = c.style_profile_id WHERE m.id = mid
$$;

CREATE OR REPLACE FUNCTION cnt_module_revision_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        NEW.material_revision := 1;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN
        IF OLD.status IN ('published','archived') OR EXISTS (SELECT 1 FROM cnt_module_material_bases WHERE module_id = OLD.id) THEN
            RAISE EXCEPTION 'Module material custody cannot be deleted' USING ERRCODE = '23514';
        END IF;
        RETURN OLD;
    END IF;
    IF (to_jsonb(NEW) - ARRAY['material_revision','status','created_at','updated_at']) IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['material_revision','status','created_at','updated_at']) THEN
        IF OLD.status IN ('published','archived') THEN
            RAISE EXCEPTION 'Published module material is immutable' USING ERRCODE = '23514';
        END IF;
        NEW.material_revision := OLD.material_revision + 1;
    ELSIF NEW.material_revision <> OLD.material_revision AND pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Module revision is owner generated' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_revision_guard BEFORE INSERT OR UPDATE OR DELETE ON cnt_modules
FOR EACH ROW EXECUTE FUNCTION cnt_module_revision_guard();

CREATE OR REPLACE FUNCTION cnt_module_dependency_revision() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    before_row jsonb := CASE WHEN TG_OP <> 'INSERT' THEN to_jsonb(OLD) ELSE '{}'::jsonb END;
    after_row jsonb := CASE WHEN TG_OP <> 'DELETE' THEN to_jsonb(NEW) ELSE '{}'::jsonb END;
    ids uuid[];
    mid uuid;
    frozen boolean;
    policy_change boolean := TG_TABLE_NAME = 'kb_sources';
BEGIN
    IF TG_OP = 'UPDATE' AND (before_row - ARRAY['created_at','updated_at']) = (after_row - ARRAY['created_at','updated_at']) THEN
        RETURN NEW;
    END IF;
    -- KB display/publication metadata is not module material. Existing KB withdrawal stays independent.
    IF TG_TABLE_NAME = 'kb_entries' AND TG_OP = 'UPDATE' AND
       (before_row - ARRAY['status','version','published_basis_id','moderated_by','moderated_at','created_at','updated_at']) =
       (after_row - ARRAY['status','version','published_basis_id','moderated_by','moderated_at','created_at','updated_at']) THEN
        RETURN NEW;
    END IF;
    IF TG_TABLE_NAME IN ('cnt_scripts','vid_storyboards','vid_generation_jobs','vid_assets') THEN
        ids := ARRAY[(before_row->>'module_id')::uuid, (after_row->>'module_id')::uuid];
    ELSIF TG_TABLE_NAME = 'vid_scenes' THEN
        SELECT array_agg(module_id) INTO ids FROM vid_storyboards WHERE id IN ((before_row->>'storyboard_id')::uuid, (after_row->>'storyboard_id')::uuid);
    ELSE
        SELECT array_agg(m.id) INTO ids FROM cnt_modules m JOIN cnt_courses c ON c.id = m.course_id JOIN kb_entries e ON e.id = c.kb_entry_id
        WHERE CASE TG_TABLE_NAME
            WHEN 'cnt_courses' THEN c.id IN ((before_row->>'id')::uuid, (after_row->>'id')::uuid)
            WHEN 'kb_entries' THEN e.id IN ((before_row->>'id')::uuid, (after_row->>'id')::uuid)
            WHEN 'kb_sources' THEN e.source_id IN ((before_row->>'id')::uuid, (after_row->>'id')::uuid)
            WHEN 'cnt_style_profiles' THEN c.style_profile_id IN ((before_row->>'id')::uuid, (after_row->>'id')::uuid)
            WHEN 'cnt_templates' THEN EXISTS (SELECT 1 FROM cnt_scripts s WHERE s.module_id = m.id AND s.template_id IN ((before_row->>'id')::uuid, (after_row->>'id')::uuid))
            ELSE false END;
    END IF;
    FOR mid IN SELECT DISTINCT unnest(ids) ORDER BY 1 LOOP
        SELECT status IN ('published','archived') INTO frozen FROM cnt_modules WHERE id = mid FOR UPDATE;
        IF frozen AND NOT policy_change THEN
            RAISE EXCEPTION 'Published module dependencies are immutable' USING ERRCODE = '23514';
        END IF;
        UPDATE cnt_modules SET material_revision = material_revision + 1 WHERE id = mid;
    END LOOP;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_dependency_revision BEFORE INSERT OR UPDATE OR DELETE ON cnt_scripts FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE INSERT OR UPDATE OR DELETE ON vid_storyboards FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE INSERT OR UPDATE OR DELETE ON vid_scenes FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE INSERT OR UPDATE OR DELETE ON vid_generation_jobs FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE INSERT OR UPDATE OR DELETE ON vid_assets FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE UPDATE OR DELETE ON cnt_courses FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE UPDATE OR DELETE ON kb_entries FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE UPDATE OR DELETE ON kb_sources FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE UPDATE OR DELETE ON cnt_style_profiles FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();
CREATE TRIGGER cnt_module_dependency_revision BEFORE UPDATE OR DELETE ON cnt_templates FOR EACH ROW EXECUTE FUNCTION cnt_module_dependency_revision();

CREATE OR REPLACE FUNCTION cnt_module_basis_custody() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    snap jsonb;
    rev bigint;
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
    NEW.material := snap->'material';
    NEW.policy := snap->'policy';
    NEW.content_hash := encode(sha256(convert_to(NEW.material::text, 'UTF8')), 'hex');
    NEW.policy_hash := encode(sha256(convert_to(NEW.policy::text, 'UTF8')), 'hex');
    NEW.school_id := CASE WHEN NEW.policy->>'scope_type' = 'org_schools' THEN (NEW.policy->>'scope_id')::uuid ELSE NULL END;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_basis_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_module_material_bases FOR EACH ROW EXECUTE FUNCTION cnt_module_basis_custody();

CREATE OR REPLACE FUNCTION cnt_module_qa_custody() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' AND OLD.material_basis_id IS NOT NULL THEN
        RAISE EXCEPTION 'Bound module QA custody is immutable' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    IF TG_OP = 'UPDATE' AND NEW.material_basis_id IS DISTINCT FROM OLD.material_basis_id THEN
        RAISE EXCEPTION 'Historical module QA cannot acquire a binding' USING ERRCODE = '23514';
    END IF;
    IF NEW.material_basis_id IS NOT NULL THEN
        PERFORM 1 FROM cnt_modules WHERE id = NEW.module_id AND status = 'qa_pending' FOR UPDATE;
        IF NOT FOUND OR NOT EXISTS (SELECT 1 FROM cnt_module_material_bases b JOIN cnt_modules m ON m.id = b.module_id
            WHERE b.id = NEW.material_basis_id AND b.module_id = NEW.module_id AND b.material_revision = m.material_revision
            AND jsonb_build_object('material', b.material, 'policy', b.policy) = cnt_module_material_snapshot(m.id)) THEN
            RAISE EXCEPTION 'Module QA requires the exact current material basis' USING ERRCODE = '23514';
        END IF;
        NEW.reviewed_at := clock_timestamp();
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER cnt_module_qa_custody BEFORE INSERT OR UPDATE OR DELETE ON cnt_qa_reviews FOR EACH ROW EXECUTE FUNCTION cnt_module_qa_custody();

CREATE OR REPLACE FUNCTION cnt_module_qa_current(rid uuid) RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE
    mid uuid;
    ref uuid;
BEGIN
    SELECT module_id INTO mid FROM cnt_qa_reviews WHERE id = rid AND verdict = 'approved' AND consistency_ok AND material_basis_id IS NOT NULL;
    IF mid IS NULL OR NOT EXISTS (SELECT 1 FROM cnt_qa_reviews r JOIN cnt_module_material_bases b ON b.id = r.material_basis_id
        JOIN cnt_modules m ON m.id = r.module_id WHERE r.id = rid AND b.module_id = m.id AND b.material_revision = m.material_revision
        AND jsonb_build_object('material', b.material, 'policy', b.policy) = cnt_module_material_snapshot(mid)
        AND r.decision_sequence = (SELECT max(decision_sequence) FROM cnt_qa_reviews WHERE module_id = mid AND material_basis_id IS NOT NULL)) THEN
        RETURN false;
    END IF;
    -- No stale successful job may hide a newer incomplete or failed consistency run.
    IF (SELECT status FROM vid_generation_jobs WHERE module_id = mid AND scene_id IS NULL AND job_type = 'consistency_check' ORDER BY created_at DESC, id DESC LIMIT 1) IS DISTINCT FROM 'succeeded' THEN
        RETURN false;
    END IF;
    IF (SELECT status FROM cnt_scripts WHERE module_id = mid ORDER BY version DESC, id DESC LIMIT 1) IS DISTINCT FROM 'approved'
        OR (SELECT status FROM vid_storyboards WHERE module_id = mid ORDER BY created_at DESC, id DESC LIMIT 1) IS DISTINCT FROM 'approved'
        OR NOT EXISTS (SELECT 1 FROM vid_scenes v JOIN vid_storyboards b ON b.id = v.storyboard_id WHERE b.module_id = mid)
        OR NOT EXISTS (SELECT 1 FROM vid_storyboards b WHERE b.module_id = mid
            AND b.script_id = (SELECT id FROM cnt_scripts WHERE module_id = mid ORDER BY version DESC, id DESC LIMIT 1)
            AND b.id = (SELECT id FROM vid_storyboards WHERE module_id = mid ORDER BY created_at DESC, id DESC LIMIT 1)) THEN
        RETURN false;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM vid_assets a JOIN vid_generation_jobs j ON j.id = a.generation_job_id
        WHERE a.module_id = mid AND a.scene_id IS NULL AND a.asset_type = 'video_clip' AND a.storage_ref <> ''
        AND j.module_id = mid AND j.scene_id IS NULL AND j.job_type = 'assembly' AND j.status = 'succeeded' AND j.output_asset_id = a.id
        AND j.id = (SELECT id FROM vid_generation_jobs WHERE module_id = mid AND scene_id IS NULL AND job_type = 'assembly' ORDER BY created_at DESC, id DESC LIMIT 1)) THEN
        RETURN false;
    END IF;
    IF EXISTS (SELECT 1 FROM vid_storyboards b JOIN cnt_scripts s ON s.id = b.script_id WHERE b.module_id = mid AND s.module_id <> mid)
        OR EXISTS (SELECT 1 FROM vid_assets a JOIN vid_generation_jobs j ON j.id = a.generation_job_id LEFT JOIN vid_scenes v ON v.id = a.scene_id LEFT JOIN vid_storyboards b ON b.id = v.storyboard_id WHERE a.module_id = mid AND (j.module_id <> mid OR j.scene_id IS DISTINCT FROM a.scene_id OR (a.scene_id IS NOT NULL AND b.module_id <> mid)))
        OR EXISTS (SELECT 1 FROM vid_generation_jobs j JOIN vid_scenes v ON v.id = j.scene_id JOIN vid_storyboards b ON b.id = v.storyboard_id WHERE j.module_id = mid AND b.module_id <> mid) THEN
        RETURN false;
    END IF;
    FOR ref IN SELECT reviewed_by FROM cnt_qa_reviews WHERE id = rid
        UNION SELECT age_rated_by FROM cnt_modules WHERE id = mid AND age_rated_by IS NOT NULL
        UNION SELECT approved_by FROM cnt_scripts WHERE module_id = mid AND approved_by IS NOT NULL
        UNION SELECT approved_by FROM vid_storyboards WHERE module_id = mid AND approved_by IS NOT NULL
        UNION SELECT e.created_by FROM kb_entries e JOIN cnt_courses c ON c.kb_entry_id = e.id JOIN cnt_modules m ON m.course_id = c.id WHERE m.id = mid
        UNION SELECT s.created_by FROM cnt_style_profiles s JOIN cnt_courses c ON c.style_profile_id = s.id JOIN cnt_modules m ON m.course_id = c.id WHERE m.id = mid
        UNION SELECT s.created_by FROM kb_sources s JOIN kb_entries e ON e.source_id = s.id JOIN cnt_courses c ON c.kb_entry_id = e.id JOIN cnt_modules m ON m.course_id = c.id WHERE m.id = mid ORDER BY 1 LOOP
        PERFORM identity.assert_canonical_reference_v1(ref);
    END LOOP;
    RETURN true;
END $$;
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE '.(new CntModuleMaterialBasis)->getTable().' ADD CONSTRAINT cnt_module_basis_rollback_safe CHECK (false)');
            DB::unprepared(<<<'SQL'
DROP FUNCTION cnt_module_qa_current(uuid);
DROP FUNCTION cnt_module_qa_custody() CASCADE;
DROP FUNCTION cnt_module_basis_custody() CASCADE;
DROP FUNCTION cnt_module_dependency_revision() CASCADE;
DROP FUNCTION cnt_module_revision_guard() CASCADE;
DROP FUNCTION cnt_module_material_snapshot(uuid);
DROP INDEX cnt_qa_legacy_module_unique;
DROP INDEX cnt_qa_decision_sequence_unique;
ALTER TABLE cnt_qa_reviews DROP COLUMN decision_sequence;
SQL);
            Schema::table((new CntQaReview)->getTable(), function (Blueprint $table): void {
                $table->dropForeign(['material_basis_id']);
                $table->dropColumn('material_basis_id');
                $table->dropIndex(['module_id']);
                $table->unique('module_id');
            });
            Schema::drop((new CntModuleMaterialBasis)->getTable());
            Schema::table((new CntModule)->getTable(), fn (Blueprint $table) => $table->dropColumn('material_revision'));
        });
    }
};
