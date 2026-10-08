<?php

declare(strict_types=1);

use Clubs\Domain\Enums\ClubStaffRole;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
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
            $table->foreignUuid('club_id')->index()->constrained(table: (new Club)->getTable())->restrictOnDelete();
            $table->foreignUuid('user_id')->index()->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('role', 15)->default('leader');
            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->index(['club_id', 'is_active']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_staff_role_domain CHECK (role IN ({$this->enumValues(ClubStaffRole::cases())}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_staff_state_sync CHECK (is_active = (ended_at IS NULL))");
    }

    public function down(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClubStaff)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
