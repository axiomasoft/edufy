<?php

declare(strict_types=1);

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

        Schema::table('kb_sources', function (Blueprint $table): void {
            $table->bigInteger('source_revision')->default(1);
        });

        Schema::create('kb_material_originals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained('kb_sources')->restrictOnDelete();
            $table->bigInteger('source_revision');
            $table->string('edition_kind', 40);
            $table->string('files_owner', 40)->default('vaulter');
            $table->uuid('file_version_id');
            $table->integer('version_number');
            $table->string('sha256', 64);
            $table->bigInteger('size_bytes');
            $table->string('content_type', 120);
            $table->string('custody_receipt_ref', 160);
            $table->uuid('operation_id')->unique();
            $table->string('input_hash', 64);
            $table->uuid('bound_by');
            $table->string('status', 20)->default('active');
            $table->timestampTz('created_at');

            $table->index(['source_id', 'source_revision', 'status']);
            $table->index(['file_version_id', 'version_number']);
        });

        Schema::create('kb_material_rights_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained('kb_sources')->restrictOnDelete();
            $table->bigInteger('source_revision');
            $table->foreignUuid('original_id')->constrained('kb_material_originals')->restrictOnDelete();
            $table->bigInteger('rights_revision');
            $table->uuid('predecessor_id')->nullable();
            $table->uuid('superseded_by_id')->nullable();
            $table->uuid('operation_id')->unique();
            $table->string('input_hash', 64);
            $table->uuid('reviewer_id');
            $table->string('authority_receipt_ref', 160);
            $table->string('evidence_ref', 160);
            $table->string('rights_basis', 40);
            $table->text('basis_reference');
            $table->string('processing_policy_ref', 160);
            $table->string('processing_policy_revision', 64);
            $table->jsonb('allowed_actions');
            $table->jsonb('denied_actions');
            $table->jsonb('allowed_purposes');
            $table->jsonb('allowed_audiences');
            $table->integer('age_min')->nullable();
            $table->integer('age_max')->nullable();
            $table->boolean('unbounded_age_adjudicated')->default(false);
            $table->jsonb('allowed_regions');
            $table->jsonb('provider_residency_constraints');
            $table->boolean('cross_border_allowed')->default(false);
            $table->timestampTz('effective_from');
            $table->timestampTz('expires_at')->nullable();
            $table->boolean('indefinite_term_adjudicated')->default(false);
            $table->string('status', 20)->default('active');
            $table->uuid('revoked_by')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->uuid('revoke_operation_id')->nullable()->unique();
            $table->timestampTz('created_at');

            $table->unique(['source_id', 'rights_revision']);
            $table->index(['source_id', 'status']);
        });

        Schema::create('kb_material_processing_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained('kb_sources')->restrictOnDelete();
            $table->bigInteger('source_revision');
            $table->foreignUuid('original_id')->constrained('kb_material_originals')->restrictOnDelete();
            $table->foreignUuid('rights_revision_id')->constrained('kb_material_rights_revisions')->restrictOnDelete();
            $table->bigInteger('rights_revision');
            $table->string('action', 64);
            $table->string('purpose', 64);
            $table->string('region', 32);
            $table->string('provider_residency', 32)->nullable();
            $table->uuid('actor_id');
            $table->string('input_hash', 64);
            $table->string('status', 32)->default('in_progress');
            $table->string('result_ref', 160)->nullable();
            $table->string('withheld_reason', 64)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('resolved_at')->nullable();

            $table->index(['source_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE kb_sources
                    ADD CONSTRAINT kb_sources_source_revision_positive_chk CHECK (source_revision >= 1)
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION kb_source_edition_revision_guard() RETURNS trigger AS $$
                DECLARE
                    edition_changed boolean;
                BEGIN
                    edition_changed := (
                        NEW.source_type IS DISTINCT FROM OLD.source_type
                        OR NEW.edition_kind IS DISTINCT FROM OLD.edition_kind
                        OR NEW.original_edition_source_id IS DISTINCT FROM OLD.original_edition_source_id
                        OR NEW.authors IS DISTINCT FROM OLD.authors
                        OR NEW.original_author IS DISTINCT FROM OLD.original_author
                        OR NEW.original_publication_year IS DISTINCT FROM OLD.original_publication_year
                        OR NEW.publisher IS DISTINCT FROM OLD.publisher
                        OR NEW.first_lawful_publication_year IS DISTINCT FROM OLD.first_lawful_publication_year
                    );

                    IF edition_changed THEN
                        IF NEW.source_revision <> OLD.source_revision AND NEW.source_revision <> OLD.source_revision + 1 THEN
                            RAISE EXCEPTION 'kb_sources.source_revision must advance monotonically by 1 on edition change';
                        END IF;
                        NEW.source_revision := OLD.source_revision + 1;
                    ELSIF NEW.source_revision IS DISTINCT FROM OLD.source_revision THEN
                        RAISE EXCEPTION 'kb_sources.source_revision cannot be modified without an edition identity change';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER kb_source_edition_revision_guard_trg
                    BEFORE UPDATE ON kb_sources
                    FOR EACH ROW EXECUTE FUNCTION kb_source_edition_revision_guard()
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE kb_material_originals
                    ADD CONSTRAINT kb_material_originals_safety_chk CHECK (
                        size_bytes > 0
                        AND size_bytes <= 33554432
                        AND version_number >= 1
                        AND source_revision >= 1
                        AND status IN ('active', 'superseded', 'revoked')
                    )
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION kb_material_original_custody() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'kb_material_originals custody rows are immutable';
                    END IF;

                    IF OLD.status <> 'active'
                        OR NEW.status NOT IN ('superseded', 'revoked')
                        OR NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.source_id IS DISTINCT FROM OLD.source_id
                        OR NEW.source_revision IS DISTINCT FROM OLD.source_revision
                        OR NEW.edition_kind IS DISTINCT FROM OLD.edition_kind
                        OR NEW.files_owner IS DISTINCT FROM OLD.files_owner
                        OR NEW.file_version_id IS DISTINCT FROM OLD.file_version_id
                        OR NEW.version_number IS DISTINCT FROM OLD.version_number
                        OR NEW.sha256 IS DISTINCT FROM OLD.sha256
                        OR NEW.size_bytes IS DISTINCT FROM OLD.size_bytes
                        OR NEW.content_type IS DISTINCT FROM OLD.content_type
                        OR NEW.custody_receipt_ref IS DISTINCT FROM OLD.custody_receipt_ref
                        OR NEW.operation_id IS DISTINCT FROM OLD.operation_id
                        OR NEW.input_hash IS DISTINCT FROM OLD.input_hash
                        OR NEW.bound_by IS DISTINCT FROM OLD.bound_by
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    THEN
                        RAISE EXCEPTION 'kb_material_originals custody rows are immutable except active->superseded/revoked transition';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER kb_material_original_custody_trg
                    BEFORE UPDATE OR DELETE ON kb_material_originals
                    FOR EACH ROW EXECUTE FUNCTION kb_material_original_custody()
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE kb_material_rights_revisions
                    ADD CONSTRAINT kb_material_rights_term_chk CHECK (
                        (expires_at IS NOT NULL AND expires_at > effective_from)
                        OR (expires_at IS NULL AND indefinite_term_adjudicated = true)
                    ),
                    ADD CONSTRAINT kb_material_rights_age_chk CHECK (
                        (age_min IS NOT NULL AND age_max IS NOT NULL AND age_min >= 0 AND age_min <= age_max)
                        OR (age_min IS NULL AND age_max IS NULL AND unbounded_age_adjudicated = true)
                    ),
                    ADD CONSTRAINT kb_material_rights_status_chk CHECK (
                        status IN ('active', 'superseded', 'revoked')
                        AND rights_revision >= 1
                        AND source_revision >= 1
                    )
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION kb_material_rights_custody() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'kb_material_rights_revisions custody rows are immutable';
                    END IF;

                    IF OLD.status <> 'active'
                        OR NEW.status NOT IN ('superseded', 'revoked')
                        OR NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.source_id IS DISTINCT FROM OLD.source_id
                        OR NEW.source_revision IS DISTINCT FROM OLD.source_revision
                        OR NEW.original_id IS DISTINCT FROM OLD.original_id
                        OR NEW.rights_revision IS DISTINCT FROM OLD.rights_revision
                        OR NEW.predecessor_id IS DISTINCT FROM OLD.predecessor_id
                        OR NEW.operation_id IS DISTINCT FROM OLD.operation_id
                        OR NEW.input_hash IS DISTINCT FROM OLD.input_hash
                        OR NEW.reviewer_id IS DISTINCT FROM OLD.reviewer_id
                        OR NEW.authority_receipt_ref IS DISTINCT FROM OLD.authority_receipt_ref
                        OR NEW.evidence_ref IS DISTINCT FROM OLD.evidence_ref
                        OR NEW.rights_basis IS DISTINCT FROM OLD.rights_basis
                        OR NEW.basis_reference IS DISTINCT FROM OLD.basis_reference
                        OR NEW.processing_policy_ref IS DISTINCT FROM OLD.processing_policy_ref
                        OR NEW.processing_policy_revision IS DISTINCT FROM OLD.processing_policy_revision
                        OR NEW.allowed_actions IS DISTINCT FROM OLD.allowed_actions
                        OR NEW.denied_actions IS DISTINCT FROM OLD.denied_actions
                        OR NEW.allowed_purposes IS DISTINCT FROM OLD.allowed_purposes
                        OR NEW.allowed_audiences IS DISTINCT FROM OLD.allowed_audiences
                        OR NEW.age_min IS DISTINCT FROM OLD.age_min
                        OR NEW.age_max IS DISTINCT FROM OLD.age_max
                        OR NEW.unbounded_age_adjudicated IS DISTINCT FROM OLD.unbounded_age_adjudicated
                        OR NEW.allowed_regions IS DISTINCT FROM OLD.allowed_regions
                        OR NEW.provider_residency_constraints IS DISTINCT FROM OLD.provider_residency_constraints
                        OR NEW.cross_border_allowed IS DISTINCT FROM OLD.cross_border_allowed
                        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from
                        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
                        OR NEW.indefinite_term_adjudicated IS DISTINCT FROM OLD.indefinite_term_adjudicated
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    THEN
                        RAISE EXCEPTION 'kb_material_rights_revisions custody rows are immutable except active->superseded/revoked transition';
                    END IF;

                    IF NEW.status = 'superseded' AND (
                        NEW.superseded_by_id IS NULL
                        OR NEW.revoked_by IS NOT NULL
                        OR NEW.revoked_at IS NOT NULL
                        OR NEW.revoke_reason IS NOT NULL
                        OR NEW.revoke_operation_id IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'kb_material_rights_revisions superseded transition requires superseded_by_id without revocation fields';
                    END IF;

                    IF NEW.status = 'revoked' AND (
                        NEW.revoked_by IS NULL
                        OR NEW.revoked_at IS NULL
                        OR NEW.revoke_reason IS NULL
                        OR btrim(NEW.revoke_reason) = ''
                        OR NEW.revoke_operation_id IS NULL
                    ) THEN
                        RAISE EXCEPTION 'kb_material_rights_revisions revoked transition requires actor, timestamp, reason, and operation_id';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER kb_material_rights_custody_trg
                    BEFORE UPDATE OR DELETE ON kb_material_rights_revisions
                    FOR EACH ROW EXECUTE FUNCTION kb_material_rights_custody()
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION kb_material_processing_attempt_custody() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'kb_material_processing_attempts custody rows are immutable';
                    END IF;

                    IF OLD.status <> 'in_progress'
                        OR NEW.status NOT IN ('committed', 'withheld_revoked', 'withheld_expired', 'withheld_stale')
                        OR NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.source_id IS DISTINCT FROM OLD.source_id
                        OR NEW.source_revision IS DISTINCT FROM OLD.source_revision
                        OR NEW.original_id IS DISTINCT FROM OLD.original_id
                        OR NEW.rights_revision_id IS DISTINCT FROM OLD.rights_revision_id
                        OR NEW.rights_revision IS DISTINCT FROM OLD.rights_revision
                        OR NEW.action IS DISTINCT FROM OLD.action
                        OR NEW.purpose IS DISTINCT FROM OLD.purpose
                        OR NEW.region IS DISTINCT FROM OLD.region
                        OR NEW.provider_residency IS DISTINCT FROM OLD.provider_residency
                        OR NEW.actor_id IS DISTINCT FROM OLD.actor_id
                        OR NEW.input_hash IS DISTINCT FROM OLD.input_hash
                        OR NEW.started_at IS DISTINCT FROM OLD.started_at
                        OR NEW.resolved_at IS NULL
                    THEN
                        RAISE EXCEPTION 'kb_material_processing_attempts custody rows are immutable except in_progress terminal transition';
                    END IF;

                    IF NEW.status <> 'committed' AND NEW.result_ref IS NOT NULL THEN
                        RAISE EXCEPTION 'Withheld material processing attempt cannot disclose result_ref';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER kb_material_processing_attempt_custody_trg
                    BEFORE UPDATE OR DELETE ON kb_material_processing_attempts
                    FOR EACH ROW EXECUTE FUNCTION kb_material_processing_attempt_custody()
            SQL);
        }
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS kb_material_processing_attempt_custody_trg ON kb_material_processing_attempts');
            DB::statement('DROP FUNCTION IF EXISTS kb_material_processing_attempt_custody()');
            DB::statement('DROP TRIGGER IF EXISTS kb_material_rights_custody_trg ON kb_material_rights_revisions');
            DB::statement('DROP FUNCTION IF EXISTS kb_material_rights_custody()');
            DB::statement('DROP TRIGGER IF EXISTS kb_material_original_custody_trg ON kb_material_originals');
            DB::statement('DROP FUNCTION IF EXISTS kb_material_original_custody()');
            DB::statement('DROP TRIGGER IF EXISTS kb_source_edition_revision_guard_trg ON kb_sources');
            DB::statement('DROP FUNCTION IF EXISTS kb_source_edition_revision_guard()');
            DB::statement('ALTER TABLE kb_sources DROP CONSTRAINT IF EXISTS kb_sources_source_revision_positive_chk');
        }

        Schema::dropIfExists('kb_material_processing_attempts');
        Schema::dropIfExists('kb_material_rights_revisions');
        Schema::dropIfExists('kb_material_originals');

        Schema::table('kb_sources', function (Blueprint $table): void {
            $table->dropColumn('source_revision');
        });
    }
};
