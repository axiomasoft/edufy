<?php

declare(strict_types=1);

use Contingent\Contracts\EducationFormProcess;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Platform\Contracts\TenantContext;

require_once __DIR__.'/../../../../Modules/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('changes a regular form without replacing the class enrollment', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $active): void {
        expect(app(EducationFormProcess::class)->fire(edge: 'form.change', enrollmentId: $active->enrollmentId, payload: ['education_form' => 'distance'], actorId: $fixture['actor']->id))->toBe('distance')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->education_form->value)->toBe('distance')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeTrue()
            ->and(StudentEnrollment::query()->where('student_id', $fixture['student']->id)->count())->toBe(1);
    });
});

it('opens an attestation row for alternative form and closes it when returning', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $active): void {
        $process = app(EducationFormProcess::class);
        $process->fire(edge: 'form.switch_to_alternative', enrollmentId: $active->enrollmentId, payload: ['education_form' => 'family', 'transitioned_at' => '2026-10-01', 'class_id' => $fixture['class']->id], actorId: $fixture['actor']->id);
        $attestation = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();
        $process->fire(edge: 'form.return_to_regular', enrollmentId: $active->enrollmentId, payload: ['transitioned_at' => '2026-10-15', 'class_id' => $fixture['class']->id], actorId: $fixture['actor']->id);

        expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason->value)->toBe('form_change')
            ->and($attestation->fresh()->left_reason->value)->toBe('attestation_end')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->education_form->value)->toBe('full_time')
            ->and(StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->count())->toBe(1);
    });
});
