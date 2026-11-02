<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentFixture;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
require_once dirname(__DIR__, 5).'/modules/school/SchoolOrg/tests/Support/EnrollmentFixture.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
if (! in_array($input['actor'], $accounts, true)) {
    throw new RuntimeException('Only this run\'s synthetic canonical accounts are allowed.');
}
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    $actor = $input['actor'];
    $school = $input['school'];
    $action = $input['action'];
    if ($action === 'seed_staff') {
        if (! School::query()->whereKey($school)->exists()) {
            School::factory()->create(['id' => $school]);
        }
        $staff = SchoolStaff::query()->updateOrCreate(['school_id' => $school, 'user_id' => $actor],
            ['position' => 'teacher', 'is_active' => true, 'hired_at' => now()->subYear()->toDateString(), 'fired_at' => null]);
        if (! StaffVerification::query()->where('school_staff_id', $staff->id)->where('status', 'approved')->exists()) {
            StaffVerification::factory()->create(['school_id' => $school, 'school_staff_id' => $staff->id, 'status' => 'approved']);
        }

        return ['staff_id' => $staff->id];
    }
    if ($action === 'revoke_staff') {
        return ['changed' => SchoolStaff::query()->where('user_id', $actor)->where('is_active', true)
            ->update(['is_active' => false, 'fired_at' => now()->toDateString()])];
    }
    if ($action === 'seed_class') {
        $existing = isset($input['students'][0])
            ? StudentEnrollment::query()->where('student_id', $input['students'][0])->where('is_active', true)->first()
            : null;
        if ($existing !== null) {
            $class = SchoolClass::query()->findOrFail($existing->class_id);
            $subject = ClassSubject::query()->where('class_id', $class->id)->firstOrFail();
            $subject->update(['teacher_id' => $actor]);
        } else {
            $year = AcademicYear::query()->where('name', '2026/2027')->first()
                ?? AcademicYear::factory()->create(['school_id' => $school]);
            $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id,
                'name' => 'Synthetic-'.bin2hex(random_bytes(5))]);
            $discipline = Discipline::factory()->create();
            $subject = ClassSubject::factory()->create(['school_id' => $school, 'class_id' => $class->id,
                'group_id' => null, 'discipline_id' => $discipline->id, 'teacher_id' => $actor]);
        }
        foreach ($input['students'] ?? [] as $student) {
            if (! SchoolEnrollment::query()->where('student_id', $student)->where('status', 'active')->exists()) {
                SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student]);
            }
            if (! StudentEnrollment::query()->where('student_id', $student)->where('is_active', true)->exists()) {
                StudentEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student, 'class_id' => $class->id]);
            }
        }

        return ['class_id' => $class->id, 'subject_id' => $subject->id];
    }
    if ($action === 'revoke_teaching') {
        return ['changed' => ClassSubject::query()->whereKey($input['subject_id'])->where('teacher_id', $actor)->update(['teacher_id' => null])];
    }
    if ($action === 'restore_teaching') {
        return ['changed' => ClassSubject::query()->whereKey($input['subject_id'])->where('class_id', $input['class_id'])->update(['teacher_id' => $actor])];
    }
    if ($action === 'class_active') {
        return ['changed' => SchoolClass::query()->whereKey($input['class_id'])->update(['is_active' => $input['active']])];
    }
    if ($action === 'class_year_current') {
        $class = SchoolClass::query()->findOrFail($input['class_id']);
        $year = AcademicYear::query()->findOrFail($class->academic_year_id);
        $previous = $year->is_current;
        $year->update(['is_current' => $input['current']]);

        return ['previous' => $previous];
    }
    if ($action === 'revoke_class_enrollment') {
        // Use the owner's existing isolated fixture authority, retaining the
        // closed episode. This is a read-boundary stimulus, not lifecycle proof.
        $row = StudentEnrollment::query()->where('student_id', $actor)->where('class_id', $input['class_id'])->where('is_active', true)->sole();

        return ['changed' => EnrollmentFixture::run(fn () => $row->update(['is_active' => false, 'left_at' => now()->toDateString(), 'left_reason' => 'class_transfer'])),
            'closed_enrollment_id' => $row->id];
    }
    if ($action === 'restore_class_enrollment') {
        SchoolClass::query()->whereKey($input['class_id'])->sole();
        if (! SchoolEnrollment::query()->where('student_id', $actor)->where('status', 'active')->exists()
            || StudentEnrollment::query()->where('student_id', $actor)->where('is_active', true)->exists()) {
            throw new RuntimeException('Synthetic restoration requires an active school episode and no active class episode.');
        }
        $row = StudentEnrollment::factory()->create(['student_id' => $actor, 'school_id' => $school, 'class_id' => $input['class_id']]);

        return ['enrollment_id' => $row->id];
    }
    if ($action === 'seed_club') {
        $club = Club::factory()->create(['school_id' => $school]);
        $staff = ClubStaff::factory()->create(['club_id' => $club->id, 'school_id' => $school, 'user_id' => $actor]);
        $verification = ClubStaffVerification::factory()->create(['school_id' => $school, 'club_staff_id' => $staff->id,
            'status' => $input['approved'] ? 'approved' : 'submitted']);
        $staff->update(['verification_id' => $verification->id]);
        foreach ($input['students'] ?? [] as $student) {
            ClubMember::factory()->create(['club_id' => $club->id, 'school_id' => $school, 'student_id' => $student,
                'created_by' => $actor, 'status' => ($input['active_member'] ?? true) ? 'active' : 'pending',
                'joined_at' => ($input['active_member'] ?? true) ? now()->subMinute() : null]);
        }

        return ['club_id' => $club->id, 'club_staff_id' => $staff->id];
    }
    if ($action === 'revoke_leadership') {
        return ['changed' => ClubStaff::query()->whereKey($input['club_staff_id'])->where('user_id', $actor)
            ->update(['is_active' => false, 'ended_at' => now()->toDateString()])];
    }
    throw new RuntimeException('Unknown School profile stimulus.');
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
