<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;

it('rejects invalid moved study weekdays at the calendar write boundary', function (string $type, ?int $weekday): void {
    $school = School::factory()->create();
    $schoolId = schoolOrgModelKey($school);
    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $type, $weekday): void {
        $year = AcademicYear::factory()->create(['school_id' => $schoolId]);
        try {
            DB::transaction(fn () => CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create([
                'school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year),
                'day_type' => $type, 'moved_from_weekday' => $weekday,
            ])));
            test()->fail('Invalid calendar weekday must be rejected before persistence.');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('23514')
                ->and($exception->getMessage())->toContain('org_calendar_days_moved_weekday');
        }
        expect(CalendarDay::query()->where('academic_year_id', schoolOrgModelKey($year))->exists())->toBeFalse();
    });
})->with([
    'missing moved weekday' => ['study_moved', null],
    'weekday below range' => ['study_moved', 0],
    'weekday above range' => ['study_moved', 8],
    'weekday on a holiday' => ['holiday', 1],
]);

it('SC-ORG-001 creates every SchoolOrg model through its factory in its school context', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => schoolOrgModelKey($type), 'network_id' => schoolOrgModelKey($network)]);

    $schoolId = schoolOrgModelKey($school);

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
        $year = AcademicYear::factory()->create(['school_id' => $schoolId]);
        $building = Building::factory()->create(['school_id' => $schoolId]);
        $room = Room::factory()->create(['school_id' => $schoolId, 'building_id' => schoolOrgModelKey($building)]);
        $class = SchoolClass::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year), 'room_id' => schoolOrgModelKey($room)]);
        $term = AcademicTerm::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year)]);
        $calendarDay = CalendarDay::withoutEvents(
            fn () => CalendarDay::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year), 'class_id' => schoolOrgModelKey($class)]),
        );

        expect([$year, $building, $room, $class, $term, $calendarDay])->each->toHaveKey('id');
    });
});

function schoolOrgModelKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('SchoolOrg factory must persist a UUID primary key.');
    }

    return $key;
}

it('creates the complete org core with type and network foreign keys', function (): void {
    foreach ([
        'org_school_types',
        'org_school_networks',
        'org_schools',
        'org_academic_years',
        'org_buildings',
        'org_rooms',
        'org_classes',
        'org_terms',
        'org_calendar_days',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});

it('uses the canonical delete policies for the org core foreign keys', function (): void {
    expect(schoolOrgForeignKeyDeleteAction(table: 'org_academic_years', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_buildings', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_rooms', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_rooms', column: 'building_id'))->toBe('n')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_classes', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_classes', column: 'academic_year_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_classes', column: 'room_id'))->toBe('n')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_terms', column: 'academic_year_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_terms', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_calendar_days', column: 'school_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_calendar_days', column: 'academic_year_id'))->toBe('r')
        ->and(schoolOrgForeignKeyDeleteAction(table: 'org_calendar_days', column: 'class_id'))->toBe('r');
});

it('provides the SchoolOrg carriers that activate the platform scope levels', function (): void {
    // C1.1: Platform owns set_scope_levels and activates a level only when its carrier table exists (D235, tested in
    // the platform module). The school half is the carrier set itself: these levels are active because these exist.
    $carriers = ['class' => 'org_classes', 'school' => 'org_schools', 'network' => 'org_school_networks', 'school_type' => 'org_school_types'];

    expect(array_map(static fn (string $table): bool => Schema::hasTable($table), $carriers))
        ->toBe([
            'class' => true,
            'school' => true,
            'network' => true,
            'school_type' => true,
        ]);
});

function schoolOrgForeignKeyDeleteAction(string $table, string $column): string
{
    return DB::scalar(
        query: <<<'SQL'
            SELECT foreign_key.confdeltype
            FROM pg_constraint AS foreign_key
            INNER JOIN pg_class AS relation ON relation.oid = foreign_key.conrelid
            INNER JOIN pg_attribute AS attribute ON attribute.attrelid = relation.oid
            WHERE foreign_key.contype = 'f'
              AND relation.relname = ?
              AND attribute.attname = ?
              AND attribute.attnum = ANY(foreign_key.conkey)
            SQL,
        bindings: [$table, $column],
    );
}
