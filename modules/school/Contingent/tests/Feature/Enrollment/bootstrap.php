<?php

declare(strict_types=1);

use Contingent\Contracts\EnrollmentData;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Database\Factories\OrgRecords;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolContextResolver;
use SchoolOrg\Tests\Support\UserRecords;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in(__DIR__);

/** @return array{school: School, class: SchoolClass, student: User, actor: User} */
function enrollmentFixture(?User $student = null, string $position = 'admin'): array
{
    $school = OrgRecords::school();
    $actor = UserRecords::create();
    $class = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $actor, $position): SchoolClass {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actor->id, 'position' => $position]);
        $year = OrgRecords::year(['school_id' => $school->id]);

        return OrgRecords::schoolClass(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    });

    return ['school' => $school, 'class' => $class, 'student' => $student ?? UserRecords::create(), 'actor' => $actor];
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
            entryOrderId: EnrollmentOrder::factory()->create(['school_id' => $fixture['school']->id, 'signed_by' => $fixture['actor']->id])->id,
            educationForm: $form,
            enrolledAt: $enrolledAt ?? now()->toDateString(),
            actorId: $fixture['actor']->id,
            classId: in_array($form, ['family', 'self_education'], true) ? null : $fixture['class']->id,
        ),
    );
    assert($result instanceof EnrollmentData);

    return $result;
}
