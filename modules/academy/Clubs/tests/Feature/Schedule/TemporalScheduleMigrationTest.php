<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Schedule;

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSchedule;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once dirname(__DIR__, 2).'/Support/functions.php';

final class TemporalScheduleMigrationTest extends ServiceTestCase
{
    use DatabaseMigrations;

    public function test_apply_rollback_and_reapply_the_temporal_exclusion_constraint(): void
    {
        $migration = dirname(__DIR__, 3).'/database/migrations/2026_09_15_030000_add_temporal_key_to_org_club_schedules.php';

        self::assertTrue(Schema::hasTable('org_club_schedules'));
        self::assertTrue(DB::table('pg_constraint')->where('conname', 'org_club_schedules_no_overlap')->exists());

        self::assertSame(0, Artisan::call('migrate:rollback', ['--path' => $migration, '--realpath' => true, '--force' => true]));
        self::assertFalse(DB::table('pg_constraint')->where('conname', 'org_club_schedules_no_overlap')->exists());

        self::assertSame(0, Artisan::call('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true]));
        self::assertTrue(DB::table('pg_constraint')->where('conname', 'org_club_schedules_no_overlap')->exists());
    }

    public function test_rejects_overlapping_schedule_rows_at_the_database_layer(): void
    {
        $school = clubsSchool();
        $tenant = app(TenantContext::class);

        $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $club = Club::factory()->create(['school_id' => $school->id]);
            ClubSchedule::factory()->create([
                'club_id' => $club->id,
                'school_id' => $school->id,
                'weekday' => 2,
                'starts_at' => '15:00:00',
                'ends_at' => '16:00:00',
                'valid_from' => '2026-09-01',
                'valid_to' => null,
            ]);

            $this->expectException(QueryException::class);
            ClubSchedule::factory()->create([
                'club_id' => $club->id,
                'school_id' => $school->id,
                'weekday' => 2,
                'starts_at' => '15:30:00',
                'ends_at' => '16:30:00',
                'valid_from' => '2026-09-01',
                'valid_to' => null,
            ]);
        });
    }
}
