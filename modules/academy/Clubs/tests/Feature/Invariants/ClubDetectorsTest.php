<?php

declare(strict_types=1);

use Clubs\Domain\Detectors\DoubleActiveMembershipDetector;
use Clubs\Domain\Detectors\DuplicateSessionDetector;
use Clubs\Domain\Detectors\MinorWithoutParentApprovalDetector;
use Clubs\Domain\Detectors\OverlappingScheduleDetector;
use Clubs\Domain\Detectors\SessionOnExcludedDayDetector;
use Clubs\Domain\Detectors\StatusFlagMismatchDetector;
use Clubs\Domain\Detectors\WrongVerificationPointerDetector;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Detectors\OrphanSchoolMembershipDetector;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/modules/academy/Clubs/tests/Invariants/bootstrap.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]));
});

it('runs all eight club detectors and returns deliberately corrupted rows', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create(['birth_date' => now()->subYears(15)->toDateString()]);
    $creator = User::factory()->create();
    $leader = User::factory()->create();
    $tenant = app(TenantContext::class);
    $year = $tenant->runFor(new TenantKey('school', $school->id), fn (): AcademicYear => AcademicYear::factory()->create([
        'school_id' => $school->id,
        'name' => '2026/2027',
    ]));

    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $platformClub = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));

    $activeMember = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'student_id' => $student->id,
        'created_by' => $creator->id,
        'status' => 'active',
        'joined_at' => now(),
    ]));
    $mismatchedMember = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'student_id' => $creator->id,
        'created_by' => $creator->id,
        'status' => 'removed',
        'left_at' => null,
    ]));
    $orphanMember = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'student_id' => $leader->id,
        'created_by' => $creator->id,
        'status' => 'active',
        'joined_at' => now(),
    ]));

    $staff = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubStaff => ClubStaff::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'user_id' => $leader->id,
        'is_active' => true,
    ]));
    $otherStaff = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubStaff => ClubStaff::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'user_id' => $creator->id,
        'is_active' => true,
    ]));
    $verification = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubStaffVerification => ClubStaffVerification::factory()->create([
        'club_staff_id' => $otherStaff->id,
        'school_id' => $school->id,
        'status' => 'approved',
    ]));

    $session = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => $school->id,
        'date' => '2026-09-14',
        'starts_at' => '15:00:00',
        'ends_at' => '16:00:00',
    ]));
    $tenant->runFor(new TenantKey('school', $school->id), fn (): CalendarDay => CalendarDay::factory()->createQuietly([
        'school_id' => $school->id,
        'academic_year_id' => $year->id,
        'date' => '2026-09-14',
        'day_type' => 'holiday',
    ]));

    [$leftSchedule, $rightSchedule] = $tenant->runFor(TenantKey::platform(), fn (): array => [
        ClubSchedule::factory()->create([
            'club_id' => $platformClub->id,
            'school_id' => null,
            'weekday' => 1,
            'starts_at' => '15:00:00',
            'ends_at' => '16:00:00',
            'valid_from' => '2026-09-01',
            'valid_to' => null,
        ]),
        ClubSchedule::factory()->create([
            'club_id' => $platformClub->id,
            'school_id' => null,
            'weekday' => 1,
            'starts_at' => '16:00:00',
            'ends_at' => '17:00:00',
            'valid_from' => '2026-09-01',
            'valid_to' => null,
        ]),
    ]);

    $duplicateMember = $tenant->runFor(new TenantKey('school', $school->id), function () use ($activeMember, $club, $creator): ClubMember {
        DB::statement('DROP INDEX IF EXISTS org_club_members_open_uniq');

        return ClubMember::factory()->create([
            'club_id' => $club->id,
            'school_id' => $club->school_id,
            'student_id' => $activeMember->student_id,
            'created_by' => $creator->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
    });
    $duplicateSession = $tenant->runFor(new TenantKey('school', $school->id), function () use ($session): ClubSession {
        DB::statement('ALTER TABLE org_club_sessions DROP CONSTRAINT IF EXISTS org_club_sessions_club_id_date_starts_at_unique');

        return ClubSession::factory()->create([
            'club_id' => $session->club_id,
            'school_id' => $session->school_id,
            'date' => $session->date,
            'starts_at' => $session->starts_at,
            'ends_at' => $session->ends_at,
        ]);
    });
    $mismatchedStaffId = $staff->id;
    $tenant->runFor(new TenantKey('school', $school->id), function () use ($staff, $verification): void {
        DB::statement('ALTER TABLE org_club_staff DROP CONSTRAINT IF EXISTS org_club_staff_state_sync');
        DB::statement('ALTER TABLE org_club_staff DROP CONSTRAINT IF EXISTS org_club_staff_own_verification_fk');
        ClubStaff::query()->whereKey($staff->id)->update([
            'is_active' => true,
            'ended_at' => '2026-09-01',
            'verification_id' => $verification->id,
        ]);
    });
    $tenant->runFor(TenantKey::platform(), function () use ($leftSchedule, $rightSchedule): void {
        DB::statement('ALTER TABLE org_club_schedules DROP CONSTRAINT IF EXISTS org_club_schedules_no_overlap');
        ClubSchedule::query()->whereKey($rightSchedule->id)->update([
            'club_id' => $leftSchedule->club_id,
            'weekday' => $leftSchedule->weekday,
            'starts_at' => '15:30:00',
            'ends_at' => '16:30:00',
            'valid_from' => $leftSchedule->valid_from,
            'valid_to' => null,
        ]);
    });

    $findings = $tenant->runFor(TenantKey::platform(), fn (): array => [
        'double_active' => app(DoubleActiveMembershipDetector::class)->ids(),
        'status_members' => app(StatusFlagMismatchDetector::class)->memberIds(),
        'status_staff' => app(StatusFlagMismatchDetector::class)->staffIds(),
        'minor_without_approval' => app(MinorWithoutParentApprovalDetector::class)->memberIds(),
        'wrong_pointer' => app(WrongVerificationPointerDetector::class)->staffIds(),
        'duplicate_sessions' => app(DuplicateSessionDetector::class)->sessionIds(),
        'excluded_day_sessions' => app(SessionOnExcludedDayDetector::class)->sessionIds(),
        'overlapping_schedules' => app(OverlappingScheduleDetector::class)->scheduleIds(),
        'orphan_memberships' => app(OrphanSchoolMembershipDetector::class)->memberIds(),
    ]);

    expect($findings['double_active'])->toContain($activeMember->id, $duplicateMember->id)
        ->and($findings['status_members'])->toContain($mismatchedMember->id)
        ->and($findings['status_staff'])->toContain($mismatchedStaffId)
        ->and($findings['minor_without_approval'])->toContain($activeMember->id)
        ->and($findings['wrong_pointer'])->toContain($staff->id)
        ->and($findings['duplicate_sessions'])->toContain($session->id, $duplicateSession->id)
        ->and($findings['excluded_day_sessions'])->toContain($session->id)
        ->and($findings['overlapping_schedules'])->toContain($leftSchedule->id, $rightSchedule->id)
        ->and($findings['orphan_memberships'])->toContain($orphanMember->id);
});
