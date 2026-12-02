<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\Tenancy\TenantSqlPolicyRegistry;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final class CalendarDayRlsTest extends ServiceTestCase
{
    use CommittedDatabase;

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_calendar_readers_and_database_policy_share_the_current_school(): void
    {
        $a = $this->seedSchool('event');
        $b = $this->seedSchool('holiday');
        OwnerRuntimeFixture::connect();

        $pdo = DB::connection()->getPdo();
        $role = $pdo->query('SELECT session_user, current_user, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        self::assertSame(['school_runtime', 'school_runtime', false, false], $role->fetch(\PDO::FETCH_NUM));
        self::assertTrue(app(TenantSqlPolicyRegistry::class)->has('org_calendar_days'));
        $visible = fn (): int => (int) $pdo->query('SELECT count(*) FROM school.org_calendar_days')->fetchColumn();
        self::assertSame(0, $visible());

        $tenant = app(TenantContext::class);
        foreach (['event' => $a, 'holiday' => $b] as $type => $selection) {
            $tenant->runFor(new TenantKey('school', $selection->schoolId), function () use ($selection, $type): void {
                // Timetable and Clubs both read this port inside their materialization transaction.
                $schedule = DB::transaction(function (): array {
                    $days = app(ScheduleSource::class)->calendar('2026-10-15');
                    self::assertSame(0, (int) DB::connection()->getPdo()->query('SELECT count(*) FROM school.org_calendar_days')->fetchColumn());

                    return $days;
                });
                self::assertSame([$type], array_column($schedule, 'type'));
                $days = app(ClassTermContextReader::class)->read($selection)->facts['calendar'];
                self::assertSame([$selection->schoolId, $selection->schoolId], array_column($days, 'school_id'));
                self::assertSame([$type, $type], array_column($days, 'day_type'));
            });
            self::assertSame(0, $visible());
        }

        // Use the same backend transaction without the application SQL guard for this policy probe.
        $raw = new PostgresConnection($pdo);
        try {
            $tenant->runFor(new TenantKey('school', $a->schoolId), fn () => app(TenantSqlTransaction::class)->run(
                fn () => $raw->table('school.org_calendar_days')->insert([
                    'id' => (string) Str::uuid(), 'school_id' => $b->schoolId, 'academic_year_id' => $b->academicYearId,
                    'date' => '2026-10-17', 'day_type' => 'event',
                ]),
            ));
            self::fail('Expected PostgreSQL to reject a foreign school_id.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }
        self::assertSame(0, $visible());
    }

    private function seedSchool(string $dayType): ClassTermSelection
    {
        $school = School::factory()->create();

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $dayType): ClassTermSelection {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $scope = ['school_id' => $school->id, 'academic_year_id' => $year->id];
            $class = SchoolClass::factory()->create($scope);
            $term = AcademicTerm::factory()->create($scope);
            foreach (['2026-10-15', '2026-10-16'] as $date) {
                CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create($scope + ['date' => $date, 'day_type' => $dayType]));
            }

            return new ClassTermSelection($school->id, $class->id, $year->id, $term->id);
        });
    }
}
