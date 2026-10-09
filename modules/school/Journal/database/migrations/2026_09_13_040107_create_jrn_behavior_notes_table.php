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
        Schema::create('jrn_behavior_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('class_session_id')->nullable()->constrained(table: 'jrn_class_sessions')->restrictOnDelete();
            $table->foreignUuid('author_id')->constrained(table: 'users')->restrictOnDelete();
            $table->string('kind', 15);
            $table->string('severity', 10)->nullable();
            $table->text('text');
            $table->boolean('is_visible_to_parent')->default(true);
            $table->uuid('ai_task_id')->nullable();
            $table->timestampsTz();
            $table->index(['student_id', 'created_at'], 'jrn_behavior_notes_student_created_idx');
        });
        DB::statement("ALTER TABLE jrn_behavior_notes ADD CONSTRAINT jrn_behavior_notes_kind_domain CHECK (kind IN ('praise', 'remark', 'incident', 'observation'))");
        DB::statement("ALTER TABLE jrn_behavior_notes ADD CONSTRAINT jrn_behavior_notes_severity_domain CHECK (severity IS NULL OR severity IN ('info', 'minor', 'major'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_behavior_notes');
    }
};
