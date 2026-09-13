<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('academic_year_id')->index()->constrained(table: (new AcademicYear)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->string('term_type', 20);
            $table->smallInteger('number');
            $table->string('name', 50);
            $table->smallInteger('grade_from')->nullable();
            $table->smallInteger('grade_to')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_terms_scope_uniq UNIQUE NULLS NOT DISTINCT (academic_year_id, term_type, number, grade_from, grade_to)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_terms_grade_pair CHECK ((grade_from IS NULL) = (grade_to IS NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_terms_grade_order CHECK (grade_from IS NULL OR grade_to >= grade_from)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_terms_range CHECK (ends_on > starts_on)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_terms_one_scheme_per_grade EXCLUDE USING gist (academic_year_id WITH =, term_type WITH <>, int4range(grade_from, grade_to, '[]') WITH &&)");
        DB::statement("CREATE INDEX org_terms_school_year_idx ON {$this->table()} (school_id, academic_year_id)");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AcademicTerm)->getTable();
    }
};
