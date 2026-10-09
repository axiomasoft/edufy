<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class)->group('GovernmentInvariants');

describe('GovernmentInvariants inv 84', function (): void {
    it('strict join limits school visibility to active history on the requested date', function (): void {
        $ministryA = Ministry::factory()->create();
        $ministryB = Ministry::factory()->create();
        $school = School::factory()->create();
        $actor = User::factory()->create();
        $tenant = app(TenantContext::class);

        $tenant->runForSchool(
            schoolId: $school->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $school->id,
                newMinistryId: $ministryA->id,
                actorId: $actor->id,
                effectiveFrom: '2026-01-01',
            ),
        );
        $tenant->runForSchool(
            schoolId: $school->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $school->id,
                newMinistryId: $ministryB->id,
                actorId: $actor->id,
                effectiveFrom: '2026-06-01',
            ),
        );

        $filter = app(JurisdictionFilter::class);
        expect($filter->schoolInMinistryOn(ministryId: $ministryA->id, schoolId: $school->id, date: '2026-03-15'))->toBeTrue()
            ->and($filter->schoolInMinistryOn(ministryId: $ministryA->id, schoolId: $school->id, date: '2026-07-01'))->toBeFalse()
            ->and($filter->schoolInMinistryOn(ministryId: $ministryB->id, schoolId: $school->id, date: '2026-07-01'))->toBeTrue();
    });

    it('negative ritual: relaxed join treats any history row as sufficient', function (): void {
        $ministryA = Ministry::factory()->create();
        $ministryB = Ministry::factory()->create();
        $school = School::factory()->create();
        $actor = User::factory()->create();
        $tenant = app(TenantContext::class);

        $tenant->runForSchool(
            schoolId: $school->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $school->id,
                newMinistryId: $ministryA->id,
                actorId: $actor->id,
                effectiveFrom: '2026-01-01',
            ),
        );
        $tenant->runForSchool(
            schoolId: $school->id,
            operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                schoolId: $school->id,
                newMinistryId: $ministryB->id,
                actorId: $actor->id,
                effectiveFrom: '2026-06-01',
            ),
        );

        $filter = app(JurisdictionFilter::class);
        $filter->strictInnerJoin = false;

        expect($filter->schoolInMinistryOn(ministryId: $ministryA->id, schoolId: $school->id, date: '2026-07-01'))->toBeTrue();
    });
});
