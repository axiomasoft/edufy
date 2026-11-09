<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_report_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('class_id');
            $table->uuid('academic_year_id');
            $table->uuid('term_id');
            $table->uuid('document_id')->nullable();
            $table->uuid('actor_id');
            $table->string('role', 40);
            $table->jsonb('allowed_actions');
            $table->unsignedInteger('assignment_revision')->default(1);
            $table->uuid('assigned_by');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'class_id', 'academic_year_id', 'term_id']);
        });

        Schema::create('org_attendance_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('class_id');
            $table->uuid('academic_year_id');
            $table->uuid('term_id');
            $table->string('state', 32)->default('draft');
            $table->unsignedInteger('current_revision')->default(1);
            $table->unsignedInteger('approved_revision')->nullable();
            $table->uuid('approved_version_id')->nullable();
            $table->unsignedInteger('assignment_revision')->default(1);
            $table->boolean('hold_active')->default(false);
            $table->string('hold_ref', 120)->nullable();
            $table->boolean('erasure_restricted')->default(false);
            $table->timestampTz('restricted_at')->nullable();
            $table->timestampsTz();
            $table->unique(['school_id', 'class_id', 'academic_year_id', 'term_id']);
        });

        Schema::create('org_attendance_report_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('document_id');
            $table->unsignedInteger('revision');
            $table->string('state', 32);
            $table->string('predecessor_sha256', 64)->nullable();
            $table->string('content_sha256', 64);
            $table->string('source_binding_sha256', 64);
            $table->string('template_sha256', 64);
            $table->jsonb('document_payload');
            $table->jsonb('policy_inputs');
            $table->uuid('author_id');
            $table->jsonb('editor_ids');
            $table->jsonb('author_confirmation')->nullable();
            $table->jsonb('review_decision')->nullable();
            $table->jsonb('preview_binding')->nullable();
            $table->jsonb('school_approval')->nullable();
            $table->timestampsTz();
            $table->unique(['document_id', 'revision']);
            $table->index(['school_id', 'document_id']);
        });

        Schema::create('org_attendance_report_subject_maps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('document_id');
            $table->unsignedInteger('revision');
            $table->uuid('subject_user_id')->index();
            $table->uuid('canonical_user_id')->index();
            $table->string('subject_role', 40);
            $table->string('erasure_status', 32)->default('active');
            $table->string('hold_ref', 120)->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'document_id', 'revision']);
        });

        Schema::create('org_attendance_report_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('document_id');
            $table->unsignedInteger('revision');
            $table->string('operation_id', 120);
            $table->uuid('actor_id');
            $table->string('action', 64);
            $table->string('reason', 255)->nullable();
            $table->string('before_sha256', 64)->nullable();
            $table->string('after_sha256', 64);
            $table->string('source_binding_sha256', 64);
            $table->jsonb('policy_snapshot');
            $table->timestampsTz();
            $table->index(['school_id', 'document_id', 'revision']);
        });

        Schema::create('org_report_command_outcomes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('caller_service', 64);
            $table->string('operation_id', 120);
            $table->uuid('document_id');
            $table->uuid('actor_id');
            $table->string('action', 64);
            $table->string('status', 32);
            $table->string('input_sha256', 64);
            $table->unsignedInteger('revision')->nullable();
            $table->jsonb('outcome_payload');
            $table->timestampsTz();
            $table->unique(['school_id', 'caller_service', 'operation_id']);
        });

        Schema::create('org_process_instances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('process_kind', 48);
            $table->string('template_key', 80);
            $table->unsignedInteger('template_version')->default(1);
            $table->string('template_sha256', 64);
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('current_revision')->default(1);
            $table->unsignedInteger('approved_revision')->nullable();
            $table->uuid('report_document_id')->nullable();
            $table->uuid('class_id')->nullable();
            $table->uuid('academic_year_id')->nullable();
            $table->uuid('term_id')->nullable();
            $table->uuid('student_id')->nullable()->index();
            $table->uuid('school_event_id')->nullable();
            $table->string('purpose', 120);
            $table->jsonb('audience_scope');
            $table->uuid('initiator_id');
            $table->uuid('author_id');
            $table->jsonb('editor_ids');
            $table->uuid('responsible_staff_id')->nullable();
            $table->uuid('reviewer_id')->nullable();
            $table->uuid('approver_id')->nullable();
            $table->unsignedInteger('assignment_revision')->default(1);
            $table->timestampTz('due_at')->nullable();
            $table->jsonb('source_bindings');
            $table->jsonb('content_payload');
            $table->string('content_sha256', 64);
            $table->string('source_binding_sha256', 64);
            $table->jsonb('author_confirmation')->nullable();
            $table->jsonb('review_decision')->nullable();
            $table->jsonb('preview_binding')->nullable();
            $table->jsonb('approval_receipt')->nullable();
            $table->boolean('hold_active')->default(false);
            $table->boolean('withdrawn')->default(false);
            $table->timestampsTz();
            $table->index(['school_id', 'process_kind']);
        });

        Schema::create('org_process_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->index();
            $table->uuid('process_id');
            $table->unsignedInteger('revision');
            $table->string('status', 32);
            $table->string('predecessor_sha256', 64)->nullable();
            $table->string('content_sha256', 64);
            $table->string('source_binding_sha256', 64);
            $table->string('template_sha256', 64);
            $table->jsonb('content_payload');
            $table->jsonb('source_bindings');
            $table->uuid('author_id');
            $table->jsonb('editor_ids');
            $table->jsonb('author_confirmation')->nullable();
            $table->jsonb('review_decision')->nullable();
            $table->jsonb('preview_binding')->nullable();
            $table->jsonb('approval_receipt')->nullable();
            $table->timestampsTz();
            $table->unique(['process_id', 'revision']);
        });

        Schema::create('org_process_work_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('process_id');
            $table->string('task_kind', 64);
            $table->uuid('assignee_id')->index();
            $table->string('status', 32)->default('pending');
            $table->timestampTz('due_at');
            $table->timestampTz('completed_at')->nullable();
            $table->jsonb('result_payload')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestampsTz();
            $table->index(['school_id', 'process_id']);
        });

        Schema::create('org_process_reminders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('process_id')->index();
            $table->uuid('work_item_id')->nullable();
            $table->uuid('recipient_id')->index();
            $table->string('reminder_kind', 64);
            $table->string('idempotency_key', 160);
            $table->string('operation_id', 120);
            $table->string('status', 32)->default('pending');
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampsTz();
            $table->unique(['school_id', 'idempotency_key']);
        });

        Schema::create('org_process_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('process_id');
            $table->unsignedInteger('revision');
            $table->string('operation_id', 120);
            $table->uuid('actor_id');
            $table->string('action', 64);
            $table->string('reason', 255)->nullable();
            $table->string('before_sha256', 64)->nullable();
            $table->string('after_sha256', 64);
            $table->timestampsTz();
            $table->index(['school_id', 'process_id']);
        });

        Schema::create('org_public_school_cards', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->unique();
            $table->uuid('public_ref')->unique();
            $table->string('state', 32)->default('published');
            $table->unsignedBigInteger('current_revision')->default(1);
            $table->string('display_name', 200)->nullable();
            $table->string('generation', 64);
            $table->boolean('human_no_pii_confirmed')->default(false);
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('org_public_school_card_journal', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('public_ref');
            $table->unsignedBigInteger('revision');
            $table->string('state', 32);
            $table->string('display_name', 200)->nullable();
            $table->string('generation', 64);
            $table->string('operation_id', 120);
            $table->uuid('actor_id')->nullable();
            $table->string('reason', 120)->nullable();
            $table->timestampsTz();
            $table->unique(['public_ref', 'revision']);
            $table->index(['school_id', 'revision']);
        });

        Schema::create('org_public_school_card_commands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('caller_service', 64);
            $table->string('operation_id', 120);
            $table->string('input_sha256', 64);
            $table->unsignedBigInteger('revision');
            $table->jsonb('outcome_payload');
            $table->timestampsTz();
            $table->unique(['school_id', 'caller_service', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_public_school_card_commands');
        Schema::dropIfExists('org_public_school_card_journal');
        Schema::dropIfExists('org_public_school_cards');
        Schema::dropIfExists('org_process_audits');
        Schema::dropIfExists('org_process_reminders');
        Schema::dropIfExists('org_process_work_items');
        Schema::dropIfExists('org_process_versions');
        Schema::dropIfExists('org_process_instances');
        Schema::dropIfExists('org_report_command_outcomes');
        Schema::dropIfExists('org_attendance_report_audits');
        Schema::dropIfExists('org_attendance_report_subject_maps');
        Schema::dropIfExists('org_attendance_report_versions');
        Schema::dropIfExists('org_attendance_reports');
        Schema::dropIfExists('org_report_assignments');
    }
};
