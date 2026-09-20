<?php

declare(strict_types=1);

use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\ClubMember;
use Identity\Contracts\StudentAgeReader;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Platform\Contracts\SettingsPort;

require_once __DIR__.'/bootstrap.php';

afterEach(function (): void {
    foreach ([SettingsPort::class, StudentAgeReader::class, ClubLeadership::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
    Mockery::close();
});

it('Inv86 blocks minor activation without parent approval when the school key is enabled', function (): void {
    $club = invariantExternalClub();
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(true);
    $settings->shouldReceive('resolve')->with('clubs.student_self_enroll', [])->andReturn(true);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->with($student->id)->andReturn(true);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(StudentAgeReader::class, $age);
    app()->instance(ClubLeadership::class, $leadership);

    clubsInvariantRunAsPlatform(function () use ($club, $student, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: clubsInvariantModelKey($club), studentId: clubsInvariantModelKey($student), createdBy: clubsInvariantModelKey($student));

        expect(fn () => $service->activate(membershipId: $membershipId, actorId: clubsInvariantModelKey($leader)))
            ->toThrow(LogicException::class);
    });
});

it('Inv86 allows activation after parent approval is recorded', function (): void {
    $club = invariantExternalClub();
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.student_self_enroll', [])->andReturn(true);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(true);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->with($student->id)->once()->andReturn(true);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->once()->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(StudentAgeReader::class, $age);
    app()->instance(ClubLeadership::class, $leadership);

    clubsInvariantRunAsPlatform(function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: clubsInvariantModelKey($club), studentId: clubsInvariantModelKey($student), createdBy: clubsInvariantModelKey($student));
        $service->recordParentApproval(membershipId: $membershipId, parentId: clubsInvariantModelKey($parent));
        $service->activate(membershipId: $membershipId, actorId: clubsInvariantModelKey($leader));

        expect(ClubMember::query()->findOrFail($membershipId)->status->value)->toBe('active');
    });
});
