<?php

declare(strict_types=1);

use Clubs\Domain\Enums\ClubSessionStatus;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Identity\Domain\Models\User;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('club_id')->index()->constrained(table: (new Club)->getTable())->restrictOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained(table: (new ClubSchedule)->getTable())->nullOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->date('date');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->foreignUuid('room_id')->nullable()->constrained(table: (new Room)->getTable())->nullOnDelete();
            $table->string('topic')->nullable();
            $table->foreignUuid('conducted_by')->nullable()->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->string('status', 20)->default('planned');
            $table->text('notes')->nullable();
            $table->timestampsTz();
            $table->unique(['club_id', 'date', 'starts_at']);
            $table->index(['club_id', 'date']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_sessions_status_domain CHECK (status IN ({$this->enumValues(ClubSessionStatus::cases())}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_sessions_time CHECK (ends_at > starts_at)");
    }

    public function down(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClubSession)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
