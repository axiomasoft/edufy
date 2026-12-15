<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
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
require dirname(__DIR__, 3).'/SchoolOrg/tests/Support/EnrollmentFixture.php';
$input = json_decode($argv[1] ?? throw new InvalidArgumentException('Missing fixture input.'), true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    if ($input['action'] === 'transfer') {
        EnrollmentFixture::run(fn () => StudentEnrollment::query()->where('student_id', $input['student'])->update(['class_id' => $input['other_class']]));

        return ['changed' => true];
    }
    if ($input['action'] === 'remove_teaching') {
        ClassSubject::query()->where('class_id', $input['class'])->where('teacher_id', $input['teacher'])->delete();

        return ['changed' => true];
    }
    if ($input['action'] === 'close_class') {
        SchoolClass::query()->whereKey($input['class'])->update(['is_active' => false]);

        return ['changed' => true];
    }
    School::factory()->create(['id' => $input['school'], 'is_active' => true]);
    $year = AcademicYear::factory()->create(['school_id' => $input['school'], 'is_current' => true]);
    $class = SchoolClass::factory()->create(['school_id' => $input['school'], 'academic_year_id' => $year->id, 'is_active' => true, 'homeroom_staff_id' => null]);
    $other = SchoolClass::factory()->create(['school_id' => $input['school'], 'academic_year_id' => $year->id, 'is_active' => true, 'homeroom_staff_id' => null]);
    SchoolStaff::factory()->create(['school_id' => $input['school'], 'user_id' => $input['teacher'], 'position' => 'teacher']);
    // Each owner process has its own Faker pool, but the discipline code is globally unique.
    ClassSubject::factory()->create(['school_id' => $input['school'], 'class_id' => $class->id, 'group_id' => null,
        'teacher_id' => $input['teacher'], 'discipline_id' => Discipline::factory()->state(['code' => 'DISC-'.$input['school']])]);
    SchoolEnrollment::factory()->create(['school_id' => $input['school'], 'student_id' => $input['student']]);
    StudentEnrollment::factory()->create(['school_id' => $input['school'], 'student_id' => $input['student'], 'class_id' => $class->id]);

    return ['class' => $class->id, 'other_class' => $other->id];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
