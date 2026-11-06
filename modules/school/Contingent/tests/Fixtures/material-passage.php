<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentFixture;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
require dirname(__DIR__, 3).'/SchoolOrg/tests/Support/EnrollmentFixture.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    if ($input['action'] === 'leave') {
        // Synthetic negative facts through the existing guarded owner fixture; no school leave-workflow claim.
        EnrollmentFixture::run(function () use ($input): void {
            SchoolEnrollment::query()->where('student_id', $input['actor'])->update(['status' => 'left', 'left_at' => now()->toDateString(), 'exit_basis' => 'parent_decision']);
            StudentEnrollment::query()->where('student_id', $input['actor'])->update(['is_active' => false, 'left_at' => now()->toDateString()]);
        });

        return ['left' => true];
    }
    School::factory()->create(['id' => $input['school'], 'is_active' => true]);
    $year = AcademicYear::factory()->create(['school_id' => $input['school'], 'is_current' => true]);
    $class = SchoolClass::factory()->create(['school_id' => $input['school'], 'academic_year_id' => $year->id, 'is_active' => true]);
    SchoolEnrollment::factory()->create(['school_id' => $input['school'], 'student_id' => $input['actor']]);
    StudentEnrollment::factory()->create(['school_id' => $input['school'], 'student_id' => $input['actor'], 'class_id' => $class->id]);

    return ['class' => $class->id];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
