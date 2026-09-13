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
        Schema::create('jrn_mark_disputes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('mark_id')->constrained(table: 'jrn_marks')->restrictOnDelete();
            $table->foreignUuid('raised_by')->constrained(table: 'users')->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 15)->default('open');
            $table->foreignUuid('resolved_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->text('resolution')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index('mark_id');
        });
        DB::statement("ALTER TABLE jrn_mark_disputes ADD CONSTRAINT jrn_mark_disputes_status_domain CHECK (status IN ('open', 'under_review', 'upheld', 'dismissed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_mark_disputes');
    }
};
