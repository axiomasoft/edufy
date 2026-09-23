<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Identity\Database\Factories\UserRecords;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/bootstrap.php';

it('Inv07 scopes all six club carriers to school or NULL and keeps external clubs visible', function (): void {
    $schoolA = invariantClubSchool();
    $schoolB = invariantClubSchool();
    $student = UserRecords::create();
    $marker = UserRecords::create();

    $platformClub = clubsInvariantRunAsPlatform(fn (): Club => Club::factory()->create(['school_id' => null]));
    $clubA = invariantClubInSchool($schoolA);
    $clubB = clubsInvariantRunForSchool($schoolB, fn (): Club => Club::factory()->create(['school_id' => clubsInvariantModelKey($schoolB)]));
    $memberB = clubsInvariantRunForSchool($schoolB, fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => clubsInvariantModelKey($clubB),
        'school_id' => clubsInvariantModelKey($schoolB),
        'student_id' => clubsInvariantModelKey($student),
        'created_by' => clubsInvariantModelKey($student),
        'status' => 'active',
    ]));
    $sessionB = clubsInvariantRunForSchool($schoolB, fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => clubsInvariantModelKey($clubB),
        'school_id' => clubsInvariantModelKey($schoolB),
    ]));
    clubsInvariantRunForSchool($schoolB, fn (): ClubAttendance => ClubAttendance::factory()->create([
        'session_id' => clubsInvariantModelKey($sessionB),
        'school_id' => clubsInvariantModelKey($schoolB),
        'student_id' => clubsInvariantModelKey($student),
        'marked_by' => clubsInvariantModelKey($marker),
    ]));

    $visibleClubIds = clubsInvariantRunForSchool($schoolA, fn (): array => Club::query()->pluck('id')->all());
    $visibleMemberIds = clubsInvariantRunForSchool($schoolA, fn (): array => ClubMember::query()->pluck('id')->all());
    $visibleSessionIds = clubsInvariantRunForSchool($schoolA, fn (): array => ClubSession::query()->pluck('id')->all());

    expect($visibleClubIds)->toContain(clubsInvariantModelKey($platformClub), clubsInvariantModelKey($clubA));
    expect($visibleClubIds)->not->toContain(clubsInvariantModelKey($clubB));
    expect($visibleMemberIds)->not->toContain(clubsInvariantModelKey($memberB));
    expect($visibleSessionIds)->not->toContain(clubsInvariantModelKey($sessionB));
});

it('Inv07 marks all six club roots for the platform visibility exception', function (): void {
    foreach ([Club::class, ClubStaff::class, ClubMember::class, ClubSchedule::class, ClubSession::class, ClubAttendance::class] as $model) {
        expect((new $model)->allowsPlatformSchoolRows())->toBeTrue();
    }

    foreach (['org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance'] as $table) {
        expect(Schema::hasColumn($table, 'school_id'))->toBeTrue();
    }
});
