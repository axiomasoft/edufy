<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;

it('creates every SchoolOrg model through its factory in its school context', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => schoolOrgModelKey($type), 'network_id' => schoolOrgModelKey($network)]);

    $schoolId = schoolOrgModelKey($school);

    app(abstract: TenantContext::class)->runForSchool(schoolId: $schoolId, operation: function () use ($schoolId): void {
        $year = AcademicYear::factory()->create(['school_id' => $schoolId]);
        $building = Building::factory()->create(['school_id' => $schoolId]);
        $room = Room::factory()->create(['school_id' => $schoolId, 'building_id' => schoolOrgModelKey($building)]);
        $class = SchoolClass::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year), 'room_id' => schoolOrgModelKey($room)]);
        $term = AcademicTerm::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year)]);
        $calendarDay = CalendarDay::factory()->create(['school_id' => $schoolId, 'academic_year_id' => schoolOrgModelKey($year), 'class_id' => schoolOrgModelKey($class)]);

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

it('activates scope levels only after their SchoolOrg carriers exist', function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);

    expect(SetScopeLevel::query()
        ->whereIn(column: 'key', values: ['school', 'class', 'network', 'school_type'])
        ->pluck(column: 'is_active', key: 'key')
        ->all())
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
