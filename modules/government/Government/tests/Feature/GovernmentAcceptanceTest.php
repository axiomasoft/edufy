<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class)->group('GovernmentInvariants');

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

it('accepts jurisdiction transfer: each ministry sees the school only for its period and snapshots stay immutable', function (): void {
    $ministryM1 = Ministry::factory()->create();
    $ministryM2 = Ministry::factory()->create();
    $school = School::factory()->create();
    $actor = User::factory()->create();
    $tenant = app(TenantContext::class);

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $school->id,
            newMinistryId: $ministryM1->id,
            actorId: $actor->id,
            effectiveFrom: '2025-09-01',
        ),
    );

    $academicYearId = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => AcademicYear::factory()->create(['school_id' => $school->id])->id,
    );

    $snapshotId = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => GovSchoolContingentSnapshot::query()->create([
            'school_id' => $school->id,
            'ministry_id' => $ministryM1->id,
            'academic_year_id' => $academicYearId,
            'snapshot_date' => '2025-12-31',
            'form_regulation_ref' => '483/2025-09-16',
            'form_okud' => '0609562',
            'reporting_year_label' => '2025/2026',
            'students_total' => 40,
            'students_by_grade' => ['5' => 40],
            'admissions_count' => 0,
            'withdrawals_count' => 0,
            'graduates_count' => 0,
            'staff_total' => 10,
            'payload' => [],
            'payload_schema_version' => 'oo1-483-v1',
            'is_backfill' => false,
        ])->id,
    );

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
            'ministry_id' => $ministryM1->id,
            'school_id' => $school->id,
            'date' => '2026-03-01',
            'students_active_count' => 38,
        ]),
    );

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $school->id,
            newMinistryId: $ministryM2->id,
            actorId: $actor->id,
            effectiveFrom: '2026-06-01',
        ),
    );

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
            'ministry_id' => $ministryM2->id,
            'school_id' => $school->id,
            'date' => '2026-07-15',
            'students_active_count' => 36,
        ]),
    );

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: function () use ($school, $ministryM1, $ministryM2): void {
            $builder = app(MinistryDashboardBuilder::class);
            expect($builder->buildRow(ministryId: $ministryM1->id, schoolId: $school->id, date: new DateTimeImmutable('2026-03-01')))->not->toBeNull()
                ->and($builder->buildRow(ministryId: $ministryM1->id, schoolId: $school->id, date: new DateTimeImmutable('2026-07-01')))->toBeNull()
                ->and($builder->buildRow(ministryId: $ministryM2->id, schoolId: $school->id, date: new DateTimeImmutable('2026-07-01')))->not->toBeNull();

            $filter = app(JurisdictionFilter::class);
            expect($filter->schoolInMinistryOn(ministryId: $ministryM1->id, schoolId: $school->id, date: '2026-09-21'))->toBeFalse()
                ->and($filter->schoolInMinistryOn(ministryId: $ministryM2->id, schoolId: $school->id, date: '2026-09-21'))->toBeTrue();
        },
    );

    expect($snapshotId)->not->toBeEmpty();
});
