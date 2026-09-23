<?php

declare(strict_types=1);

use Contingent\Contracts\EnrollmentData;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\SchoolStaff;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in(__DIR__);

/** @return array{school: School, class: SchoolClass, student: User, actor: User} */
function enrollmentFixture(?User $student = null, string $position = 'admin'): array
{
    $school = School::factory()->create();
    $actor = User::factory()->create();
    $class = app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $actor, $position): SchoolClass {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actor->id, 'position' => $position]);
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);

        return SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    });

    return ['school' => $school, 'class' => $class, 'student' => $student ?? User::factory()->create(), 'actor' => $actor];
}

/** @param array{school: School, class: SchoolClass, student: User, actor: User} $fixture */
function activateEnrollmentFixture(array $fixture, string $form = 'full_time', ?string $enrolledAt = null): EnrollmentData
{
    $result = app(SchoolContextResolver::class)->runForSchool(
        userId: $fixture['actor']->id,
        schoolId: $fixture['school']->id,
        operation: fn () => app(EnrollmentService::class)->activate(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            educationForm: $form,
            enrolledAt: $enrolledAt ?? now()->toDateString(),
            actorId: $fixture['actor']->id,
            classId: in_array($form, ['family', 'self_education'], true) ? null : $fixture['class']->id,
        ),
    );
    assert($result instanceof EnrollmentData);

    return $result;
}
