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
        Schema::create('jrn_absence_episodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('reason', 20);
            $table->string('excuse_kind', 25)->nullable();
            // FK и реальный файл принадлежат P5; до этого не принимаем фиктивный ID.
            $table->uuid('document_file_id')->nullable();
            $table->string('status', 20)->default('declared');
            $table->foreignUuid('declared_by')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('confirmed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->string('comment', 200)->nullable();
            $table->timestampsTz();
            $table->index(['student_id', 'starts_on'], 'jrn_absence_episodes_student_idx');
            $table->index(['school_id', 'starts_on'], 'jrn_absence_episodes_school_idx');
        });
        DB::statement("CREATE UNIQUE INDEX jrn_absence_episodes_open_uniq ON jrn_absence_episodes (student_id) WHERE ends_on IS NULL AND status IN ('declared','confirmed')");
        DB::statement("ALTER TABLE jrn_absence_episodes ADD CONSTRAINT jrn_absence_episodes_reason_domain CHECK (reason IN ('sick','family','school_event','competition','quarantine','other')), ADD CONSTRAINT jrn_absence_episodes_excuse_domain CHECK (excuse_kind IS NULL OR excuse_kind IN ('medical_certificate','parent_note','order','none')), ADD CONSTRAINT jrn_absence_episodes_status_domain CHECK (status IN ('declared','confirmed','rejected','cancelled')), ADD CONSTRAINT jrn_absence_episodes_range CHECK (ends_on IS NULL OR ends_on >= starts_on), ADD CONSTRAINT jrn_absence_episodes_confirm_sync CHECK ((status = 'confirmed') = (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL))");
        Schema::table('jrn_attendance', function (Blueprint $table): void {
            $table->uuid('marked_by')->nullable()->change();
            $table->foreignUuid('absence_episode_id')->nullable()->constrained(table: 'jrn_absence_episodes')->restrictOnDelete();
            $table->string('source', 10)->default('manual');
        });
        DB::statement('CREATE INDEX jrn_attendance_episode_idx ON jrn_attendance (absence_episode_id) WHERE absence_episode_id IS NOT NULL');
        DB::statement("ALTER TABLE jrn_attendance ADD CONSTRAINT jrn_attendance_source_domain CHECK (source IN ('manual','episode')), ADD CONSTRAINT jrn_attendance_episode_sync CHECK ((source = 'episode') = (absence_episode_id IS NOT NULL)), ADD CONSTRAINT jrn_attendance_marked_by_sync CHECK ((source = 'manual') = (marked_by IS NOT NULL))");
        // Внутренний журнал обратимого эффекта: исходная строка и ручное переопределение
        // сохраняются независимо от текущего source, включая перекрывающиеся эпизоды.
        Schema::create('jrn_attendance_episode_effects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('episode_id')->constrained(table: 'jrn_absence_episodes')->restrictOnDelete();
            $table->foreignUuid('class_session_id')->constrained(table: 'jrn_class_sessions')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->jsonb('previous')->nullable();
            $table->boolean('overridden')->default(false);
            $table->foreignUuid('applied_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['episode_id', 'class_session_id']);
            $table->index(['school_id', 'student_id', 'class_session_id'], 'jrn_episode_effects_student_idx');
        });
    }

    public function down(): void
    {
        // NOT NULL ниже отклонит rollback при активных выведенных строках.
        // PostgreSQL откатит всю DDL-транзакцию; посещаемость не удаляется молча.
        Schema::dropIfExists('jrn_attendance_episode_effects');
        DB::statement('ALTER TABLE jrn_attendance DROP CONSTRAINT jrn_attendance_source_domain, DROP CONSTRAINT jrn_attendance_episode_sync, DROP CONSTRAINT jrn_attendance_marked_by_sync');
        Schema::table('jrn_attendance', function (Blueprint $table): void {
            $table->dropForeign(['absence_episode_id']);
            $table->dropColumn(['absence_episode_id', 'source']);
            $table->uuid('marked_by')->nullable(false)->change();
        });
        Schema::dropIfExists('jrn_absence_episodes');
    }
};
