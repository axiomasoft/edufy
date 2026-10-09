<?php

declare(strict_types=1);

use Government\Application\Ministry\SchoolJurisdictionWriteGuard;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class)->group('GovernmentInvariants');

describe('GovernmentInvariants inv 83', function (): void {
    it('detector finds a single write path to school ministry denorm via SchoolJurisdictionService', function (): void {
        $serviceSource = file_get_contents(base_path('modules/government/Government/src/Domain/Ministry/Services/SchoolJurisdictionService.php'));
        $guardSource = file_get_contents(base_path('modules/government/Government/src/Application/Ministry/SchoolJurisdictionWriteGuard.php'));

        expect($serviceSource)->toContain('updateMinistry')
            ->and($guardSource)->toContain('SchoolJurisdictionService');
    });

    it('change_school_jurisdiction updates history and denorm atomically', function (): void {
        $school = School::factory()->create();
        $ministryA = Ministry::factory()->create();
        $ministryB = Ministry::factory()->create();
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

        $tenant->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $ministryB): void {
                expect(SchoolMinistryHistory::query()->where('school_id', $school->id)->count())->toBe(2)
                    ->and(SchoolMinistryHistory::query()->where('school_id', $school->id)->whereNull('valid_to')->value('ministry_id'))
                    ->toBe($ministryB->id)
                    ->and($school->fresh()->ministry_id)->toBe($ministryB->id);
            },
        );
    });

    it('negative ritual: direct denorm write outside the service is blocked', function (): void {
        $school = School::factory()->create(['ministry_id' => Ministry::factory()->create()->id]);

        expect(fn () => $school->update(['ministry_id' => Ministry::factory()->create()->id]))
            ->toThrow(LogicException::class, 'school-ministry-denorm-write-outside-service');
    });

    it('negative ritual: write guard rejects ministry_id updates without SchoolJurisdictionService frame', function (): void {
        expect(fn () => app(SchoolJurisdictionWriteGuard::class)->assertAllowed())
            ->toThrow(LogicException::class, 'school-ministry-denorm-write-outside-service');
    });
});
