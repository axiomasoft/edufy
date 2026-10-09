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
        // Замороженные SQL-имена: историческая миграция не импортирует живые модели/enum.
        Schema::create('jrn_class_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('class_id')->nullable()->constrained(table: 'org_classes')->restrictOnDelete();
            $table->foreignUuid('group_id')->nullable()->constrained(table: 'org_class_groups')->restrictOnDelete();
            $table->foreignUuid('class_subject_id')->constrained(table: 'idt_class_subjects')->restrictOnDelete();
            $table->foreignUuid('timetable_entry_id')->nullable()->constrained(table: 'sch_timetable_entries')->restrictOnDelete();
            $table->date('date');
            $table->foreignUuid('period_id')->nullable()->constrained(table: 'sch_periods')->restrictOnDelete();
            $table->string('topic')->nullable();
            $table->foreignUuid('conducted_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('planned_teacher_id')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('room_id')->nullable()->constrained(table: 'org_rooms')->restrictOnDelete();
            $table->string('status', 20)->default('planned');
            $table->string('delivery_mode', 10)->default('onsite');
            $table->text('notes')->nullable();
            $table->timestampsTz();
            $table->index(['class_id', 'date']);
            $table->index(['group_id', 'date']);
            $table->index(['school_id', 'date']);
        });
        DB::statement('ALTER TABLE jrn_class_sessions ADD CONSTRAINT jrn_class_sessions_slot_uniq UNIQUE NULLS NOT DISTINCT (class_subject_id, date, period_id)');
        DB::statement('ALTER TABLE jrn_class_sessions ADD CONSTRAINT jrn_class_sessions_audience_xor CHECK ((class_id IS NULL) <> (group_id IS NULL))');
        DB::statement("ALTER TABLE jrn_class_sessions ADD CONSTRAINT jrn_class_sessions_status_domain CHECK (status IN ('planned', 'held', 'cancelled'))");
        DB::statement("ALTER TABLE jrn_class_sessions ADD CONSTRAINT jrn_class_sessions_delivery_domain CHECK (delivery_mode IN ('onsite', 'remote'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_class_sessions');
    }
};
