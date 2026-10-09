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
        Schema::table('idt_enrollment_leaves', function (Blueprint $table): void {
            $table->uuid('school_id')->nullable();
        });
        DB::statement('UPDATE idt_enrollment_leaves AS l SET school_id = e.school_id FROM idt_school_enrollments AS e WHERE e.id = l.enrollment_id');
        DB::statement('ALTER TABLE idt_enrollment_leaves ALTER COLUMN school_id SET NOT NULL');
        Schema::table('idt_enrollment_leaves', function (Blueprint $table): void {
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->index(['school_id', 'ended_at']);
        });
        // P2.2 already owns idt_enrollment_leaves_open_uniq and no_overlap.
    }

    public function down(): void
    {
        Schema::table('idt_enrollment_leaves', function (Blueprint $table): void {
            $table->dropForeign(['school_id']);
            $table->dropIndex(['school_id', 'ended_at']);
            $table->dropColumn('school_id');
        });
    }
};
