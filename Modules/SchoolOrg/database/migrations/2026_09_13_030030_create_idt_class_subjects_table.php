<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('class_id')->nullable()->index()->constrained(table: (new SchoolClass)->getTable())->restrictOnDelete();
            $table->foreignUuid('group_id')->nullable()->index()->constrained(table: (new ClassGroup)->getTable())->restrictOnDelete();
            $table->foreignUuid('discipline_id')->index()->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->uuid('teacher_id')->nullable()->index();
            $table->smallInteger('hours_per_week')->nullable();
            $table->uuid('scale_id')->nullable()->index();
            $table->boolean('ai_enabled')->default(true);
            $table->timestampsTz();
            $table->foreign('teacher_id')->references('id')->on('users')->nullOnDelete();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT idt_class_subjects_audience_xor CHECK ((class_id IS NULL) <> (group_id IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClassSubject)->getTable();
    }
};
