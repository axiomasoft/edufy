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
        Schema::create('lsn_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->string('source', 30);
            $table->foreignUuid('created_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('class_id')->nullable()->constrained(table: 'org_classes')->restrictOnDelete();
            $table->foreignUuid('study_group_id')->nullable()->constrained(table: 'org_class_groups')->restrictOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('discipline_id')->constrained(table: 'edu_disciplines')->restrictOnDelete();
            $table->foreignUuid('class_session_id')->nullable()->constrained(table: 'jrn_class_sessions')->restrictOnDelete();
            $table->string('title')->nullable();
            $table->text('description');
            $table->jsonb('topics')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->boolean('due_visible_to_parent')->default(true);
            $table->timestampTz('created_at')->nullable();
            $table->index(['school_id', 'class_id']);
            $table->index(['school_id', 'study_group_id']);
            $table->index(['school_id', 'student_id']);
        });
        DB::statement('ALTER TABLE lsn_assignments ADD CONSTRAINT lsn_assignments_audience_xor CHECK (num_nonnulls(class_id, study_group_id, student_id) = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('lsn_assignments');
    }
};
