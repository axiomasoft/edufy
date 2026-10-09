<?php

declare(strict_types=1);

use AiCore\Domain\Models\KnowledgeMapEntry;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

function govFixtureSchoolUnderMinistry(Ministry $ministry, string $effectiveFrom = '2026-01-01'): School
{
    $school = School::factory()->create();
    $actor = User::factory()->create();
    app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $school->id,
            newMinistryId: $ministry->id,
            actorId: $actor->id,
            effectiveFrom: $effectiveFrom,
        ),
    );

    return $school;
}

it('school_without_active_history_is_absent_from_vitrine', function (): void {
    $ministry = Ministry::factory()->create();
    $school = School::factory()->create();
    $date = new DateTimeImmutable('2026-03-01');

    $row = app(MinistryDashboardBuilder::class)->buildRow(
        ministryId: $ministry->id,
        schoolId: $school->id,
        date: $date,
    );

    expect($row)->toBeNull();
});

it('school_transferred_is_visible_only_for_period_of_subordination', function (): void {
    $ministryA = Ministry::factory()->create();
    $ministryB = Ministry::factory()->create();
    $school = govFixtureSchoolUnderMinistry(ministry: $ministryA, effectiveFrom: '2026-01-01');
    $actor = User::factory()->create();
    app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $school->id,
            newMinistryId: $ministryB->id,
            actorId: $actor->id,
            effectiveFrom: '2026-06-01',
        ),
    );

    $builder = app(MinistryDashboardBuilder::class);
    expect($builder->buildRow(ministryId: $ministryA->id, schoolId: $school->id, date: new DateTimeImmutable('2026-03-15')))->not->toBeNull()
        ->and($builder->buildRow(ministryId: $ministryA->id, schoolId: $school->id, date: new DateTimeImmutable('2026-07-01')))->toBeNull()
        ->and($builder->buildRow(ministryId: $ministryB->id, schoolId: $school->id, date: new DateTimeImmutable('2026-07-01')))->not->toBeNull();
});

it('rebuild_job_is_idempotent', function (): void {
    $row = new GovMinistrySchoolStatsDaily([
        'attendance_rate' => '0.9100',
        'avg_mark' => '4.20',
        'students_active_count' => 12,
        'students_active_by_class' => ['class-a' => 12],
        'classes_count' => 1,
        'staff_active_count' => 3,
    ]);

    $job = app(RebuildMinistryStatsDailyJob::class);
    $samePayload = new ReflectionMethod($job, 'samePayload');
    $samePayload->setAccessible(true);
    $payload = [
        'attendance_rate' => $row->attendance_rate,
        'avg_mark' => $row->avg_mark,
        'students_active_count' => $row->students_active_count,
        'students_active_by_class' => $row->students_active_by_class,
        'classes_count' => $row->classes_count,
        'staff_active_count' => $row->staff_active_count,
    ];

    expect($samePayload->invoke($job, $row, $payload))->toBeTrue();
});

it('registry_rejects_perimeter_forbidden_models', function (): void {
    $registry = app(GovSourceRegistry::class);

    expect(fn () => $registry->assertRegisterable(modelClass: KnowledgeMapEntry::class))
        ->toThrow(InvalidArgumentException::class);
});
