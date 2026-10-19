<?php

declare(strict_types=1);

use Contingent\Contracts\EducationFormProcess;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-FORM-001 changes a regular form without replacing the class enrollment', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
        expect(app(EducationFormProcess::class)->fire(edge: 'form.change', enrollmentId: $active->enrollmentId, payload: ['education_form' => 'distance'], actorId: $fixture['actor']->id))->toBe('distance')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->education_form->value)->toBe('distance')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeTrue()
            ->and(StudentEnrollment::query()->where('student_id', $fixture['student']->id)->count())->toBe(1);
    });
});

it('opens an attestation row for alternative form and closes it when returning', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
        $process = app(EducationFormProcess::class);
        $process->fire(edge: 'form.switch_to_alternative', enrollmentId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['education_form' => 'family', 'transitioned_at' => '2026-10-01', 'class_id' => $fixture['class']->id], edge: 'form.switch_to_alternative', subjectId: null), actorId: $fixture['actor']->id);
        $attestation = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();
        $process->fire(edge: 'form.return_to_regular', enrollmentId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2026-10-15', 'class_id' => $fixture['class']->id], edge: 'form.return_to_regular', subjectId: null), actorId: $fixture['actor']->id);

        expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason?->value)->toBe('form_change')
            ->and($attestation->refresh()->left_reason?->value)->toBe('attestation_end')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->education_form->value)->toBe('full_time')
            ->and(StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->count())->toBe(1);
    });
});

it('FSM-10 AC-5 denies school B staff returning a school A student to regular form and audits the attempt', function (): void {
    $a = enrollmentFixture();
    $active = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $active, $b): void {
        $process = app(EducationFormProcess::class);
        $process->fire(
            edge: 'form.switch_to_alternative',
            enrollmentId: $active->enrollmentId,
            payload: EnrollmentOrderFixture::payload(['education_form' => 'family', 'transitioned_at' => '2026-10-01', 'class_id' => $a['class']->id], edge: 'form.switch_to_alternative', subjectId: null),
            actorId: $a['actor']->id,
        );

        $schoolEnrollment = SchoolEnrollment::query()->findOrFail($active->enrollmentId);
        $before = $schoolEnrollment->getAttributes();
        $attestation = StudentEnrollment::query()->where('student_id', $a['student']->id)->where('school_id', $a['school']->id)->where('is_active', true)->firstOrFail();
        $attestationBefore = $attestation->getAttributes();
        $auditCount = AuditLog::query()->where('action', 'form.return_to_regular.denied')->count();

        expect($schoolEnrollment->education_form->value)->toBe('family');
        expect(fn () => $process->fire(
            edge: 'form.return_to_regular',
            enrollmentId: $active->enrollmentId,
            payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2026-10-15', 'class_id' => $a['class']->id], edge: 'form.return_to_regular', subjectId: null),
            actorId: $b['actor']->id,
        ))->toThrow(LogicException::class);

        expect(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getAttributes())->toEqual($before)
            ->and(StudentEnrollment::query()->findOrFail($attestation->id)->getAttributes())->toEqual($attestationBefore)
            ->and(StudentEnrollment::query()->where('student_id', $a['student']->id)->where('school_id', $a['school']->id)->where('is_active', true)->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'form.return_to_regular.denied')->count())->toBe($auditCount + 1);
    });
});
