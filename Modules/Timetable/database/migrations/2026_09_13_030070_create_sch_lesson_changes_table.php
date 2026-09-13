<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->date('date');
            $table->foreignUuid('timetable_entry_id')->nullable()->index()->constrained(table: (new TimetableEntry)->getTable())->restrictOnDelete();
            $table->string('change_type', 20);
            $table->date('moved_to_date')->nullable();
            $table->foreignUuid('substitute_teacher_id')->nullable()->index()->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->foreignUuid('room_id')->nullable()->index()->constrained(table: (new Room)->getTable())->nullOnDelete();
            $table->foreignUuid('period_id')->nullable()->index()->constrained(table: (new Period)->getTable())->nullOnDelete();
            $table->foreignUuid('class_subject_id')->nullable()->index()->constrained(table: (new ClassSubject)->getTable())->restrictOnDelete();
            $table->text('comment')->nullable();
            $table->foreignUuid('created_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['school_id', 'date']);
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_lesson_changes_type CHECK (change_type IN ('cancelled', 'substituted', 'room_changed', 'moved', 'added'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_lesson_changes_moved_date CHECK ((change_type = 'moved') = (moved_to_date IS NOT NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_lesson_changes_added_subject CHECK ((change_type = 'added') = (class_subject_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LessonChange)->getTable();
    }
};
