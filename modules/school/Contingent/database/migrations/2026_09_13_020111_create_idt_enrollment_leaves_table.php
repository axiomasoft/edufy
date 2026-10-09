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
        Schema::create('idt_enrollment_leaves', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('enrollment_id')->index();
            $table->date('starts_at');
            $table->date('planned_until')->nullable();
            $table->date('ended_at')->nullable();
            $table->string('reason', 150)->nullable();
            $table->uuid('created_by');
            $table->timestampsTz();
            $table->foreign('enrollment_id')->references('id')->on('idt_school_enrollments')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE idt_enrollment_leaves ADD CONSTRAINT idt_enrollment_leaves_range CHECK (ended_at IS NULL OR ended_at > starts_at)');
        DB::statement('ALTER TABLE idt_enrollment_leaves ADD CONSTRAINT idt_enrollment_leaves_no_overlap EXCLUDE USING gist (enrollment_id WITH =, daterange(starts_at, ended_at, \'[)\') WITH &&)');
        DB::statement('CREATE UNIQUE INDEX idt_enrollment_leaves_open_uniq ON idt_enrollment_leaves (enrollment_id) WHERE ended_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_enrollment_leaves');
    }
};
