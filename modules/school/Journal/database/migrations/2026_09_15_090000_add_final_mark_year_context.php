<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Journal\Domain\Models\Mark;
use SchoolOrg\Domain\Models\AcademicYear;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->marksTable(), function (Blueprint $table): void {
            $table->foreignUuid('academic_year_id')
                ->nullable()
                ->constrained(table: (new AcademicYear)->getTable())
                ->restrictOnDelete();
        });

        DB::statement('DROP INDEX jrn_marks_terminal_slot_uniq');
        DB::statement("CREATE UNIQUE INDEX jrn_marks_term_root_uniq ON {$this->marksTable()} (student_id, class_subject_id, term_id, mark_kind) NULLS NOT DISTINCT WHERE mark_kind = 'term' AND corrects_mark_id IS NULL");
        DB::statement("CREATE UNIQUE INDEX jrn_marks_year_exam_root_uniq ON {$this->marksTable()} (student_id, class_subject_id, academic_year_id, mark_kind) NULLS NOT DISTINCT WHERE mark_kind IN ('year', 'exam') AND corrects_mark_id IS NULL");
        DB::statement("ALTER TABLE {$this->marksTable()} ADD CONSTRAINT jrn_marks_final_year_context CHECK ((mark_kind NOT IN ('year', 'exam')) OR academic_year_id IS NOT NULL)");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE {$this->marksTable()} DROP CONSTRAINT jrn_marks_final_year_context");
        DB::statement('DROP INDEX jrn_marks_year_exam_root_uniq');
        DB::statement('DROP INDEX jrn_marks_term_root_uniq');
        DB::statement("CREATE UNIQUE INDEX jrn_marks_terminal_slot_uniq ON {$this->marksTable()} (student_id, class_subject_id, term_id, mark_kind) NULLS NOT DISTINCT WHERE mark_kind IN ('term', 'year', 'exam') AND corrects_mark_id IS NULL");
        Schema::table($this->marksTable(), function (Blueprint $table): void {
            $table->dropForeign(['academic_year_id']);
            $table->dropColumn('academic_year_id');
        });
    }

    private function marksTable(): string
    {
        return (new Mark)->getTable();
    }
};
