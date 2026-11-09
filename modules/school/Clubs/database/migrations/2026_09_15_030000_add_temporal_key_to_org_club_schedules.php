<?php

declare(strict_types=1);

use Clubs\Domain\Models\ClubSchedule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement(<<<SQL
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint WHERE conname = 'org_club_schedules_no_overlap'
                ) THEN
                    ALTER TABLE {$this->table()}
                        ADD CONSTRAINT org_club_schedules_no_overlap
                        EXCLUDE USING gist (
                            club_id WITH =,
                            weekday WITH =,
                            tsrange((date '2000-01-01' + starts_at), (date '2000-01-01' + ends_at), '[)') WITH &&,
                            daterange(valid_from, valid_to, '[)') WITH &&
                        );
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<SQL
            ALTER TABLE {$this->table()}
                DROP CONSTRAINT IF EXISTS org_club_schedules_no_overlap
        SQL);
    }

    private function table(): string
    {
        return (new ClubSchedule)->getTable();
    }
};
