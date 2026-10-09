<?php

declare(strict_types=1);

use Clubs\Domain\Enums\ClubAttendanceStatus;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubSession;
use Identity\Domain\Models\User;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('session_id')->constrained(table: (new ClubSession)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('student_id')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->string('status', 15);
            $table->string('comment')->nullable();
            $table->foreignUuid('marked_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['session_id', 'student_id']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_attendance_status_domain CHECK (status IN ({$this->enumValues(ClubAttendanceStatus::cases())}))");
    }

    public function down(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClubAttendance)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
