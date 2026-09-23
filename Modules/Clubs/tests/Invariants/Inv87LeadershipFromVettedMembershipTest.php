<?php

declare(strict_types=1);

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Identity\Database\Factories\UserRecords;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/bootstrap.php';

it('Inv87 denies leadership without an approved verification pointer', function (): void {
    $school = invariantClubSchool();
    $club = invariantClubInSchool($school);
    $user = UserRecords::create();

    clubsInvariantRunForSchool($school, function () use ($club, $user, $school): void {
        $staff = ClubStaff::factory()->create([
            'club_id' => clubsInvariantModelKey($club),
            'school_id' => clubsInvariantModelKey($school),
            'user_id' => clubsInvariantModelKey($user),
            'is_active' => true,
            'verification_id' => null,
        ]);

        expect(app(ClubLeadership::class)->canLead(userId: clubsInvariantModelKey($user), clubId: clubsInvariantModelKey($club)))->toBeFalse()
            ->and($staff->is_active)->toBeTrue();
    });
});

it('Inv87 grants leadership only when the approved verification belongs to the same staff row', function (): void {
    $school = invariantClubSchool();
    $club = invariantClubInSchool($school);
    $user = UserRecords::create();

    clubsInvariantRunForSchool($school, function () use ($club, $user, $school): void {
        $staff = ClubStaff::factory()->create([
            'club_id' => clubsInvariantModelKey($club),
            'school_id' => clubsInvariantModelKey($school),
            'user_id' => clubsInvariantModelKey($user),
            'is_active' => true,
        ]);
        $verification = ClubStaffVerification::factory()->create([
            'club_staff_id' => clubsInvariantModelKey($staff),
            'school_id' => clubsInvariantModelKey($school),
            'status' => 'approved',
        ]);
        $staff->forceFill(['verification_id' => clubsInvariantModelKey($verification)])->save();

        expect(app(ClubLeadership::class)->canLead(userId: clubsInvariantModelKey($user), clubId: clubsInvariantModelKey($club)))->toBeTrue();
    });
});

it('Inv87 keeps club leadership out of AzGuard permission grants', function (): void {
    $source = File::get(base_path('config/az-guard.php'));

    expect($source)->not->toMatch('/\b(?:club_leader|own_club_only)\b/i');
});
