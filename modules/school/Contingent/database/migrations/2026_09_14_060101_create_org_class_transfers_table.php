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
        Schema::create('org_class_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('status', 20)->default('requested');
            $table->uuid('student_id')->index();
            $table->uuid('from_class_id');
            $table->uuid('to_class_id');
            $table->uuid('initiated_by');
            $table->string('reason', 200)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('resolved_at')->nullable();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('from_class_id')->references('id')->on('org_classes')->restrictOnDelete();
            $table->foreign('to_class_id')->references('id')->on('org_classes')->restrictOnDelete();
            $table->foreign('initiated_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->index(['school_id', 'status']);
        });
        DB::statement("ALTER TABLE org_class_transfers ADD CONSTRAINT org_class_transfers_status_domain CHECK (status IN ('requested','approved','reassigned','cancelled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('org_class_transfers');
    }
};
