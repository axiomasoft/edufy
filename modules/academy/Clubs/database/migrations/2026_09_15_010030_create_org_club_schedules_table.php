<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSchedule;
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
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('club_id')->index()->constrained(table: (new Club)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->smallInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->foreignUuid('room_id')->nullable()->constrained(table: (new Room)->getTable())->nullOnDelete();
            $table->string('place')->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestampsTz();
            $table->index(['club_id', 'weekday']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_schedules_weekday CHECK (weekday BETWEEN 1 AND 7)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_schedules_time CHECK (ends_at > starts_at)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_schedules_range CHECK (valid_to IS NULL OR valid_to > valid_from)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_schedules_no_overlap EXCLUDE USING gist (club_id WITH =, weekday WITH =, tsrange((date '2000-01-01' + starts_at), (date '2000-01-01' + ends_at), '[)') WITH &&, daterange(valid_from, valid_to, '[)') WITH &&)");
    }

    public function down(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClubSchedule)->getTable();
    }
};
