<?php

declare(strict_types=1);

use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSession;
use Clubs\Policies\ClubAttendancePolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Database\Factories\UserRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

require_once __DIR__.'/bootstrap.php';

it('Inv01 requires marked_by on club attendance and keeps AI columns out of the contour', function (): void {
    expect(Schema::hasColumn('org_club_attendance', 'marked_by'))->toBeTrue()
        ->and(Schema::hasColumn('org_club_attendance', 'ai_task_id'))->toBeFalse()
        ->and(Schema::hasColumn('org_club_attendance', 'source'))->toBeFalse();

    $nullable = DB::table('information_schema.columns')
        ->where('table_name', 'org_club_attendance')
        ->where('column_name', 'marked_by')
        ->value('is_nullable');

    expect($nullable)->toBe('NO');

    $club = invariantExternalClub();
    $student = UserRecords::create();
    $session = clubsInvariantRunAsPlatform(fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => clubsInvariantModelKey($club),
        'school_id' => null,
    ]));

    clubsInvariantExpectQueryException(fn () => clubsInvariantRunAsPlatform(fn (): ClubAttendance => ClubAttendance::factory()->create([
        'session_id' => clubsInvariantModelKey($session),
        'school_id' => null,
        'student_id' => clubsInvariantModelKey($student),
        'marked_by' => null,
    ])));

    $actor = UserRecords::create();
    $sessionWithInterval = clubsInvariantRunAsPlatform(fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => clubsInvariantModelKey($club),
        'school_id' => null,
        'date' => '2026-09-08',
        'starts_at' => '17:00:00',
        'ends_at' => '18:00:00',
    ]));
    clubsInvariantRunAsPlatform(fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => clubsInvariantModelKey($club),
        'student_id' => clubsInvariantModelKey($student),
        'school_id' => null,
        'status' => 'left',
        'joined_at' => '2026-09-01T00:00:00+03:00',
        'left_at' => '2026-09-08T19:00:00+03:00',
        'created_by' => clubsInvariantModelKey($actor),
    ]));
    $tenant = app(TenantContext::class);
    /** @var ClubLeadership&MockInterface $leadership */
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->andReturnTrue();
    /** @var SchoolMembershipReader&MockInterface $memberships */
    $memberships = Mockery::mock(SchoolMembershipReader::class);
    $policy = new ClubAttendancePolicy($tenant, $leadership, $memberships, app(SchoolReader::class));

    clubsInvariantRunAsPlatform(fn () => $policy->authorize(clubsInvariantModelKey($actor), $sessionWithInterval, clubsInvariantModelKey($student)));

    expect(true)->toBeTrue();
});
