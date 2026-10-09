<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('class_id')->nullable()->index()->constrained(table: (new SchoolClass)->getTable())->restrictOnDelete();
            $table->foreignUuid('group_id')->nullable()->index()->constrained(table: (new ClassGroup)->getTable())->restrictOnDelete();
            $table->foreignUuid('class_subject_id')->index()->constrained(table: (new ClassSubject)->getTable())->restrictOnDelete();
            $table->smallInteger('weekday');
            $table->foreignUuid('period_id')->index()->constrained(table: (new Period)->getTable())->restrictOnDelete();
            $table->foreignUuid('room_id')->nullable()->index()->constrained(table: (new Room)->getTable())->nullOnDelete();
            $table->foreignUuid('teacher_id')->nullable()->index()->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->foreignUuid('substitution_for_teacher_id')->nullable()->index()->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->string('substitution_reason', 100)->nullable();
            $table->string('week_parity', 10)->default('any');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestampsTz();
            $table->index(['class_id', 'weekday']);
            $table->index(['group_id', 'weekday']);
            $table->index(['school_id', 'weekday']);
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_tte_audience_xor CHECK ((class_id IS NULL) <> (group_id IS NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_tte_substitution_sync CHECK (substitution_for_teacher_id IS NULL OR (teacher_id IS NOT NULL AND teacher_id <> substitution_for_teacher_id))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_tte_substitution_reason CHECK (substitution_reason IS NULL OR substitution_for_teacher_id IS NOT NULL)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_timetable_entries_weekday CHECK (weekday BETWEEN 1 AND 7)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_timetable_entries_week_parity CHECK (week_parity IN ('any', 'odd', 'even'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_timetable_entries_range CHECK (valid_to IS NULL OR valid_to > valid_from)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT sch_timetable_entries_no_overlap EXCLUDE USING gist (class_subject_id WITH =, weekday WITH =, period_id WITH =, week_parity WITH =, daterange(valid_from, valid_to, '[)') WITH &&)");
        DB::statement("CREATE INDEX sch_tte_substitution_idx ON {$this->table()} (substitution_for_teacher_id, valid_from) WHERE substitution_for_teacher_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX sch_timetable_entries_open_uniq ON {$this->table()} (class_subject_id, weekday, period_id, week_parity) WHERE valid_to IS NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TimetableEntry)->getTable();
    }
};
