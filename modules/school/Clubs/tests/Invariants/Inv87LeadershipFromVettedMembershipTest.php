<?php

declare(strict_types=1);

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/bootstrap.php';

it('Inv87 denies leadership without an approved verification pointer', function (): void {
    $school = invariantClubSchool();
    $club = invariantClubInSchool($school);
    $user = clubsAccount();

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
    $user = clubsAccount();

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

it('Inv87 reads platform leadership from a school and isolates school-only verification', function (): void {
    $school = invariantClubSchool();
    $other = invariantClubSchool();
    $user = clubsAccount()->id;
    $shared = invariantExternalClub();
    $local = invariantClubInSchool($school);
    $active = function (Club $club) use ($user): void {
        $staff = ClubStaff::factory()->create(['club_id' => $club->id, 'school_id' => $club->school_id, 'user_id' => $user]);
        $verification = ClubStaffVerification::factory()->create(['club_staff_id' => $staff->id, 'school_id' => $staff->school_id, 'status' => 'approved']);
        $staff->forceFill(['verification_id' => $verification->id])->save();
    };
    clubsInvariantRunAsPlatform(fn () => $active($shared));
    clubsInvariantRunForSchool($school, fn () => $active($local));

    $reader = app(ClubLeadership::class);
    clubsInvariantRunForSchool($other, function () use ($reader, $user, $shared, $local): void {
        expect($reader->canLead($user, $shared->id))->toBeTrue()
            ->and($reader->canLead($user, $local->id))->toBeFalse();
    });
});

it('Inv87 keeps club leadership out of AzGuard permission grants', function (): void {
    // Other school modules consume Identity grants. Clubs must neither consume those operations nor
    // turn its approved leadership pointer into a permission grant.
    foreach (File::allFiles(dirname(__DIR__, 2).'/src') as $file) {
        expect(File::get($file->getPathname()))->not->toContain('identity.account_grants.')
            ->and(File::get($file->getPathname()))->not->toMatch('/AzGuard|az-guard|\\bgrant(?:s|Permission)\\(/');
    }
});
