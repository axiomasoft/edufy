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
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::create('erasure_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('subject_user_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('requested_by')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->constrained(table: 'org_schools')->restrictOnDelete();
            $table->timestampTz('requested_at');
            $table->timestampTz('sla_due_at');
            $table->string('status', 20)->default('received');
            $table->timestampTz('completed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->jsonb('reports')->default('{}');
            $table->timestampsTz();
            $table->index(['school_id', 'status', 'id']);
            $table->index(['school_id', 'status', 'sla_due_at', 'id']);
        });
        DB::statement("ALTER TABLE erasure_requests ADD CONSTRAINT erasure_requests_status_check CHECK (status IN ('received','in_progress','completed','rejected'))");
        DB::statement("ALTER TABLE erasure_requests ADD CONSTRAINT erasure_requests_terminal_check CHECK ((status = 'completed') = (completed_at IS NOT NULL) AND (status = 'rejected') = (rejection_reason IS NOT NULL) AND sla_due_at >= requested_at)");
        DB::statement("CREATE UNIQUE INDEX erasure_requests_one_open_subject ON erasure_requests (subject_user_id) WHERE status IN ('received','in_progress')");
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('erasure_requests');
    }
};
