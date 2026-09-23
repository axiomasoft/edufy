<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('academic_year_id')->index()->constrained(table: (new AcademicYear)->getTable())->restrictOnDelete();
            $table->foreignUuid('class_id')->nullable()->index()->constrained(table: (new SchoolClass)->getTable())->restrictOnDelete();
            $table->string('name', 50);
            $table->string('kind', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_class_groups_scope_uniq UNIQUE NULLS NOT DISTINCT (school_id, academic_year_id, class_id, name)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_class_groups_kind_domain CHECK (kind IS NULL OR kind IN ('language','level','elective','profile','stream','other'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_class_groups_kind_scope CHECK (class_id IS NOT NULL OR kind IS NULL OR kind IN ('profile','stream','elective','other'))");
        DB::statement("CREATE INDEX org_class_groups_school_idx ON {$this->table()} (school_id, academic_year_id)");
        DB::statement("CREATE INDEX org_class_groups_class_idx ON {$this->table()} (class_id) WHERE class_id IS NOT NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClassGroup)->getTable();
    }
};
