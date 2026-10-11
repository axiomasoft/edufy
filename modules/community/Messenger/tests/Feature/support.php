<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Application\Ports\Academy\ClubLeadership;
use Messenger\Application\Ports\Academy\ClubMembershipReader;
use Messenger\Application\Ports\Identity\AgeBand;
use Messenger\Application\Ports\Identity\StudentAgeReader;
use Messenger\Application\Ports\Platform\SettingsPort;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Contracts\MessengerPort;
use Messenger\Database\Seeders\MessengerPolicySeeder;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentFixture;

function messengerSeedPolicies(): void
{
    config(['messenger.driver' => 'fake']);

    messengerRunPlatform(function (): void {
        (new MessengerPolicySeeder)->run();
    });
}

function messengerSeedChatom(): void
{
    config(['messenger.driver' => 'chatom']);

    messengerRunPlatform(function (): void {
        (new MessengerPolicySeeder)->run();
    });
}

/**
 * @return array{type: string, url: string, size_bytes: int, name: string, meta: array<string, int>}
 */
function messengerSampleAttachment(): array
{
    return [
        'type' => 'image',
        'url' => 'https://cdn.example.test/messenger/photo.png',
        'size_bytes' => 2048,
        'name' => 'photo.png',
        'meta' => ['width' => 120],
    ];
}

function messengerRunPlatform(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
}

function messengerRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
}

function messengerMockStudentAge(?bool $isMinor): void
{
    app()->forgetInstance(MessengerGate::class);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->andReturn($isMinor);
    $age->shouldReceive('ageBand')->andReturn(match ($isMinor) {
        true => AgeBand::Child,
        false => AgeBand::Adult,
        null => AgeBand::Unknown,
    });
    app()->instance(StudentAgeReader::class, $age);
}

function messengerMockClubLeadership(bool $canLead): void
{
    app()->forgetInstance(MessengerGate::class);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->andReturn($canLead);
    app()->instance(ClubLeadership::class, $leadership);
}

function messengerMockClubMembership(bool $isMember, bool $belongsToSchool = true): void
{
    app()->forgetInstance(MessengerGate::class);
    $members = Mockery::mock(ClubMembershipReader::class);
    $members->shouldReceive('isActiveMember')->andReturn($isMember);
    $members->shouldReceive('belongsToSchool')->andReturn($belongsToSchool);
    app()->instance(ClubMembershipReader::class, $members);
}

/**
 * @return array{school: School, class: SchoolClass, teacher: User, student: User, staff: SchoolStaff}
 */
function messengerClassFixture(
    bool $enrollStudent = true,
    bool $teacherTeaches = false,
    bool $homeroom = false,
    ?School $school = null,
    ?User $teacher = null,
    ?User $student = null,
): array {
    $school ??= School::factory()->create();
    $teacher ??= User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
    $student ??= User::factory()->create(['birth_date' => now()->subYears(14)->toDateString()]);

    return messengerRunForSchool(schoolId: $school->id, operation: function () use ($school, $teacher, $student, $enrollStudent, $teacherTeaches, $homeroom): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $staff = SchoolStaff::factory()->create([
            'school_id' => $school->id,
            'user_id' => $teacher->id,
            'position' => 'teacher',
            'is_active' => true,
        ]);
        $class = SchoolClass::factory()->create([
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
            'homeroom_staff_id' => $homeroom ? $staff->id : null,
        ]);

        if ($enrollStudent) {
            EnrollmentFixture::run(operation: function () use ($school, $class, $student): void {
                StudentEnrollment::factory()->create([
                    'school_id' => $school->id,
                    'student_id' => $student->id,
                    'class_id' => $class->id,
                    'enrolled_at' => '2026-09-01',
                    'is_active' => true,
                ]);
            });
        }

        if ($teacherTeaches) {
            ClassSubject::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'group_id' => null,
                'teacher_id' => $teacher->id,
                'discipline_id' => Discipline::factory(),
            ]);
        }

        return compact('school', 'class', 'teacher', 'student', 'staff');
    });
}

/**
 * @return array{school: School, club: Club, leader: User, student: User}
 */
function messengerClubFixture(bool $member = true, ?School $school = null): array
{
    $school ??= School::factory()->create();
    $leader = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
    $student = User::factory()->create(['birth_date' => now()->subYears(14)->toDateString()]);

    return messengerRunForSchool(schoolId: $school->id, operation: function () use ($school, $leader, $student, $member): array {
        $club = Club::factory()->create(['school_id' => $school->id, 'is_active' => true]);

        if ($member) {
            ClubMember::factory()->create([
                'club_id' => $club->id,
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => 'active',
                'joined_at' => '2026-09-01T00:00:00+03:00',
                'left_at' => null,
                'created_by' => $leader->id,
            ]);
        }

        return compact('school', 'club', 'leader', 'student');
    });
}

afterEach(function (): void {
    foreach ([
        StudentAgeReader::class,
        ClubLeadership::class,
        ClubMembershipReader::class,
        ClassTeachingReader::class,
        SettingsPort::class,
        MessengerGate::class,
        ConnectionPolicyResolver::class,
        MessengerPort::class,
    ] as $abstract) {
        app()->forgetInstance($abstract);
    }

    app(TenantContext::class)->clear();
    Mockery::close();
});
