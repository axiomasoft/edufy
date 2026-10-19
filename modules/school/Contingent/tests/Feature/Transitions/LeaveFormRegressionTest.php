<?php

declare(strict_types=1);

use Contingent\Contracts\EducationFormProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\LeaveProcess;
use Contingent\Domain\Fsm\Guards\FormGuard;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

/** @return array{array<mixed>,array<mixed>,array<mixed>,int,int} */
function leaveFormEffects(): array
{
    return [StudentEnrollment::query()->get()->toArray(), SchoolEnrollment::query()->get()->toArray(), EnrollmentLeave::query()->get()->toArray(), AuditLog::query()->count(), DomainEventOutbox::query()->count()];
}

it('preserves inv93 for leave then form and rejects direct attestation opening', function (string $form): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $form): void {
        app(LeaveProcess::class)->grant($active->enrollmentId, EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant'), $f['actor']->id);
        $before = leaveFormEffects();
        $payload = ['education_form' => $form, 'class_id' => $f['class']->id, 'transitioned_at' => '2026-09-15'];
        expect(fn () => app(EducationFormProcess::class)->fire('form.switch_to_alternative', $active->enrollmentId, EnrollmentOrderFixture::payload($payload, edge: 'form.switch_to_alternative', subjectId: $active->enrollmentId), $f['actor']->id))->toThrow(LogicException::class)
            ->and(fn () => app(StateMachinePort::class)->create('form.attestation_open', 'attestation', [...$payload, 'student_id' => $f['student']->id, 'school_id' => $f['school']->id], $f['actor']->id))->toThrow(LogicException::class)
            ->and(leaveFormEffects())->toBe($before)
            ->and(StudentEnrollment::query()->where('is_active', true)->count())->toBe(0);
        // The non-roster form edge remains legal during leave.
        app(EducationFormProcess::class)->fire('form.change', $active->enrollmentId, ['education_form' => 'distance'], $f['actor']->id);
        expect(StudentEnrollment::query()->where('is_active', true)->count())->toBe(0)
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->status->value)->toBe('academic_leave');
    });
})->with(['family', 'self_education']);

it('enforces the leave rule at the shared writer even with a permissive creation guard', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        app(LeaveProcess::class)->grant($active->enrollmentId, EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant'), $f['actor']->id);
        $machines = app(StateMachinePort::class);
        $machines->registerCreation('writer_leave_probe', 'form.attestation_open', fn () => new NamedCreationTransition(
            name: 'form.attestation_open', from: '[*]', to: 'attestation_active', guard: fn () => true, policy: fn () => true,
            action: fn () => app(EnrollmentService::class)->openClassEnrollment($f['student']->id, $f['school']->id, $f['class']->id, '2026-09-15'),
        ));
        $before = leaveFormEffects();
        expect(fn () => $machines->create('form.attestation_open', 'writer_leave_probe', [], $f['actor']->id))->toThrow(LogicException::class, 'active school episode')
            ->and(leaveFormEffects())->toBe($before);
    });
});

it('preserves inv93 for form then leave then return without touching the other school', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $f['student']);
    $bActive = activateEnrollmentFixture($b, enrolledAt: '2026-09-01');
    $bBefore = app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), fn () => leaveFormEffects());
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $forms = app(EducationFormProcess::class);
        $leaves = app(LeaveProcess::class);
        $forms->fire('form.switch_to_alternative', $active->enrollmentId, EnrollmentOrderFixture::payload(['education_form' => 'family', 'transitioned_at' => '2026-09-05', 'class_id' => $f['class']->id], edge: 'form.switch_to_alternative', subjectId: $active->enrollmentId), $f['actor']->id);
        $attestation = StudentEnrollment::query()->where('is_active', true)->sole();
        $leaves->grant($active->enrollmentId, EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant'), $f['actor']->id);
        expect($attestation->refresh()->left_reason?->value)->toBe('academic_leave')->and(StudentEnrollment::query()->where('is_active', true)->count())->toBe(0);
        $before = leaveFormEffects();
        $school = SchoolEnrollment::query()->findOrFail($active->enrollmentId);
        expect(app(FormGuard::class)->canReturnToRegular($school->attributesToArray(), ['class_id' => $f['class']->id]))->toBeFalse()
            ->and(fn () => $forms->fire('form.return_to_regular', $active->enrollmentId, EnrollmentOrderFixture::payload(['transitioned_at' => '2026-09-15', 'class_id' => $f['class']->id], edge: 'form.return_to_regular', subjectId: $active->enrollmentId), $f['actor']->id))->toThrow(LogicException::class)
            ->and(leaveFormEffects())->toBe($before);
        $leaves->fire('leave.return', $active->enrollmentId, EnrollmentOrderFixture::payload(['returned_at' => '2026-09-15', 'class_id' => $f['class']->id], edge: 'leave.return', subjectId: $active->enrollmentId), $f['actor']->id);
        expect($school->refresh()->status->value)->toBe('active')->and($school->refresh()->education_form->value)->toBe('family')
            ->and(EnrollmentLeave::query()->whereNull('ended_at')->count())->toBe(0)->and(StudentEnrollment::query()->where('is_active', true)->count())->toBe(1);
        $forms->fire('form.return_to_regular', $active->enrollmentId, EnrollmentOrderFixture::payload(['transitioned_at' => '2026-09-16', 'class_id' => $f['class']->id], edge: 'form.return_to_regular', subjectId: $active->enrollmentId), $f['actor']->id);
        expect($school->refresh()->education_form->value)->toBe('full_time')->and(StudentEnrollment::query()->where('is_active', true)->count())->toBe(1);
        $before = leaveFormEffects();
        expect(fn () => $leaves->fire('leave.return', $active->enrollmentId, EnrollmentOrderFixture::payload(['returned_at' => '2026-09-16', 'class_id' => $f['class']->id], edge: 'leave.return', subjectId: $active->enrollmentId), $f['actor']->id))->toThrow(LogicException::class)->and(leaveFormEffects())->toBe($before);
    });
    // carrier_outbox has no school_id column yet (envelope tenant remains pending), so the other school's untouched effects are
    // its tenant carriers and audit; the outbox count is shared across schools.
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), fn () => expect(array_slice(leaveFormEffects(), 0, 4))->toBe(array_slice($bBefore, 0, 4)));
});

it('rolls back all leave return writes if opening or publication fails', function (string $failure): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    $b = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $b, $failure): void {
        $leaves = app(LeaveProcess::class);
        $leaves->grant($active->enrollmentId, EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant'), $f['actor']->id);
        $before = leaveFormEffects();
        if ($failure === 'outbox') {
            DB::connection()->beforeExecuting(function (string $sql): void {
                if (str_starts_with($sql, 'insert into "carrier_outbox"')) {
                    throw new RuntimeException('return publication failed');
                }
            });
        }
        expect(fn () => $leaves->fire('leave.return', $active->enrollmentId, EnrollmentOrderFixture::payload(['returned_at' => '2026-09-15', 'class_id' => $failure === 'class' ? $b['class']->id : $f['class']->id], edge: 'leave.return', subjectId: $active->enrollmentId), $f['actor']->id))->toThrow($failure === 'class' ? LogicException::class : RuntimeException::class)
            ->and(leaveFormEffects())->toBe($before);
    });
})->with(['class', 'outbox']);
