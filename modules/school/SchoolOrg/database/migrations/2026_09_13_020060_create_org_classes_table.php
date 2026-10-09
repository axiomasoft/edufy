<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->string('name', 50);
            $table->smallInteger('grade')->nullable();
            $table->foreignUuid('academic_year_id')->index()->constrained(table: (new AcademicYear)->getTable())->restrictOnDelete();
            // The staff FK is deliberately deferred to P2.2 to break org_classes ↔ idt_school_staff.
            $table->foreignUuid('room_id')->nullable()->index()->constrained(table: (new Room)->getTable())->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new SchoolClass)->getTable();
    }
};
