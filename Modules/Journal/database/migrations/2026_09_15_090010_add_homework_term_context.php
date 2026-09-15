<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use SchoolOrg\Domain\Models\AcademicTerm;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->assignmentsTable(), function (Blueprint $table): void {
            $table->foreignUuid('term_id')
                ->nullable()
                ->constrained(table: (new AcademicTerm)->getTable())
                ->restrictOnDelete();
        });
        Schema::table($this->submissionsTable(), function (Blueprint $table): void {
            $table->foreignUuid('term_id')
                ->nullable()
                ->constrained(table: (new AcademicTerm)->getTable())
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->submissionsTable(), function (Blueprint $table): void {
            $table->dropForeign(['term_id']);
            $table->dropColumn('term_id');
        });
        Schema::table($this->assignmentsTable(), function (Blueprint $table): void {
            $table->dropForeign(['term_id']);
            $table->dropColumn('term_id');
        });
    }

    private function assignmentsTable(): string
    {
        return (new Assignment)->getTable();
    }

    private function submissionsTable(): string
    {
        return (new Submission)->getTable();
    }
};
