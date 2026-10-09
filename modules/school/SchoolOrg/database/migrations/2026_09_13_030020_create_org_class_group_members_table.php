<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('group_id')->index()->constrained(table: (new ClassGroup)->getTable())->cascadeOnDelete();
            $table->uuid('student_id')->index();
            $table->timestampsTz();
            // A3.1: no cross-service FK to identity.users (owner ID only, ADR-006)
            $table->unique(['group_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClassGroupMember)->getTable();
    }
};
