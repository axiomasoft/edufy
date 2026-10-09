<?php

declare(strict_types=1);

use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('change_school_jurisdiction_is_atomic_on_rollback', function (): void {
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

    try {
        DB::transaction(function () use ($school, $ministryB, $actor, $tenant): void {
            $tenant->runForSchool(
                schoolId: $school->id,
                operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
                    schoolId: $school->id,
                    newMinistryId: $ministryB->id,
                    actorId: $actor->id,
                    effectiveFrom: '2026-06-01',
                ),
            );
            throw new RuntimeException('rollback fixture');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('rollback fixture');
    }

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: function () use ($school, $ministryA): void {
            expect(SchoolMinistryHistory::query()->where('school_id', $school->id)->whereNull('valid_to')->value('ministry_id'))
                ->toBe($ministryA->id)
                ->and($school->fresh()->ministry_id)->toBe($ministryA->id);
        },
    );
});

it('direct_update_of_org_schools_ministry_id_is_forbidden', function (): void {
    $school = School::factory()->create(['ministry_id' => null]);

    expect(fn () => $school->update(['ministry_id' => Ministry::factory()->create()->id]))
        ->toThrow(LogicException::class);
});

it('forbidden_ministry_denorm_update_on_autocommit_connection_leaves_row_history_and_outbox_unchanged', function (): void {
    $connection = DB::connection();
    while ($connection->transactionLevel() > 0) {
        $connection->rollBack();
    }

    $ministryA = Ministry::factory()->create();
    $school = School::factory()->create(['ministry_id' => $ministryA->id]);
    $intruder = Ministry::factory()->create()->id;
    $tenant = app(TenantContext::class);
    [$historyCount, $outboxCount] = $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn (): array => [
            SchoolMinistryHistory::query()->where('school_id', $school->id)->count(),
            DomainEventOutbox::query()->where('name', 'gov.school.jurisdiction_changed')->count(),
        ],
    );

    expect($connection->transactionLevel())->toBe(0);

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: function () use ($school, $intruder): void {
            expect(fn () => $school->update(['ministry_id' => $intruder]))
                ->toThrow(LogicException::class, 'school-ministry-denorm-write-outside-service');
        },
    );

    $tenant->runForSchool(
        schoolId: $school->id,
        operation: function () use ($school, $ministryA, $historyCount, $outboxCount, $intruder): void {
            expect(DB::table('org_schools')->where('id', $school->id)->value('ministry_id'))->toBe($ministryA->id)
                ->and(SchoolMinistryHistory::query()->where('school_id', $school->id)->count())->toBe($historyCount)
                ->and(DomainEventOutbox::query()->where('name', 'gov.school.jurisdiction_changed')->count())->toBe($outboxCount);

            expect(fn () => DB::table('org_schools')->where('id', $school->id)->update(['ministry_id' => $intruder]))
                ->toThrow(LogicException::class, 'school-ministry-denorm-write-outside-service');

            expect(DB::table('org_schools')->where('id', $school->id)->value('ministry_id'))->toBe($ministryA->id);
        },
    );
});

it('forbidden_ministry_denorm_update_still_blocked_after_connection_reconnect', function (): void {
    $connection = DB::connection();
    while ($connection->transactionLevel() > 0) {
        $connection->rollBack();
    }

    $ministryA = Ministry::factory()->create();
    $school = School::factory()->create(['ministry_id' => $ministryA->id]);
    $intruder = Ministry::factory()->create()->id;

    $connection->reconnect();

    app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: function () use ($school, $intruder): void {
            expect(fn () => School::query()->whereKey($school->id)->update(['ministry_id' => $intruder]))
                ->toThrow(LogicException::class, 'school-ministry-denorm-write-outside-service');
        },
    );

    expect(DB::table('org_schools')->where('id', $school->id)->value('ministry_id'))->toBe($ministryA->id);
});

it('change_school_jurisdiction_updates_history_and_denorm', function (): void {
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
            expect(SchoolMinistryHistory::query()->where('school_id', $school->id)->whereNull('valid_to')->value('ministry_id'))
                ->toBe($ministryB->id)
                ->and($school->fresh()->ministry_id)->toBe($ministryB->id);
        },
    );
    $tenant->runForSchool(
        schoolId: $school->id,
        operation: fn () => expect(DomainEventOutbox::query()->where('name', 'gov.school.jurisdiction_changed')->exists())->toBeTrue(),
    );
});
