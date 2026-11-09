<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$school = School::factory()->create(['id' => $input['school']]);
app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($input, $school): void {
    $year = AcademicYear::factory()->create(['school_id' => $school->id]);
    $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $input['student']]);
    SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $input['director'], 'position' => 'director']);
});
echo json_encode(['school' => $school->id, 'student' => $input['student']], JSON_THROW_ON_ERROR);
