<?php

declare(strict_types=1);

use Contingent\Contracts\LeaveProcess;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-LEAVE-001 closes a class on academic leave and opens a new row on return', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
        $process = app(LeaveProcess::class);
        $process->grant(enrollmentId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant', subjectId: null), actorId: $fixture['actor']->id);
        $leave = EnrollmentLeave::query()->where('enrollment_id', $active->enrollmentId)->whereNull('ended_at')->firstOrFail();

        expect(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->status->value)->toBe('academic_leave')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeFalse()
            ->and($process->fire(edge: 'leave.return', subjectId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['returned_at' => '2026-09-15', 'class_id' => $fixture['class']->id], edge: 'leave.return', subjectId: $active->enrollmentId), actorId: $fixture['actor']->id))->toBe('active')
            ->and($leave->refresh()->ended_at?->toDateString())->toBe('2026-09-15')
            ->and(StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->count())->toBe(1);
    });
});

it('extends the existing episode and rejects both another edge and another open database row', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
        $process = app(LeaveProcess::class);
        $process->grant(enrollmentId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10', 'planned_until' => '2026-10-01'], edge: 'leave.grant', subjectId: null), actorId: $fixture['actor']->id);
        $leave = EnrollmentLeave::query()->where('enrollment_id', $active->enrollmentId)->whereNull('ended_at')->firstOrFail();
        $process->fire(edge: 'leave.extend', subjectId: $leave->id, payload: ['planned_until' => '2026-11-01'], actorId: $fixture['actor']->id);

        expect($leave->refresh()->planned_until?->toDateString())->toBe('2026-11-01')
            ->and(EnrollmentLeave::query()->where('enrollment_id', $active->enrollmentId)->count())->toBe(1)
            ->and(fn () => $process->grant(enrollmentId: $active->enrollmentId, payload: EnrollmentOrderFixture::payload(['starts_at' => '2026-09-11'], edge: 'leave.grant', subjectId: null), actorId: $fixture['actor']->id))->toThrow(LogicException::class)
            ->and(fn () => EnrollmentLeave::factory()->create(['school_id' => $fixture['school']->id, 'enrollment_id' => $active->enrollmentId, 'starts_at' => '2026-09-12']))->toThrow(QueryException::class);
    });
});

it('keeps a second school untouched and appends a second leave after return', function (): void {
    $a = enrollmentFixture();
    $aActive = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);
    $bActive = activateEnrollmentFixture($b, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $aActive): void {
        $process = app(LeaveProcess::class);
        $process->grant(enrollmentId: $aActive->enrollmentId, payload: EnrollmentOrderFixture::payload(['starts_at' => '2026-09-10'], edge: 'leave.grant', subjectId: null), actorId: $a['actor']->id);
        $process->fire(edge: 'leave.return', subjectId: $aActive->enrollmentId, payload: EnrollmentOrderFixture::payload(['returned_at' => '2026-09-15', 'class_id' => $a['class']->id], edge: 'leave.return', subjectId: $aActive->enrollmentId), actorId: $a['actor']->id);
        $process->grant(enrollmentId: $aActive->enrollmentId, payload: EnrollmentOrderFixture::payload(['starts_at' => '2026-10-01'], edge: 'leave.grant', subjectId: null), actorId: $a['actor']->id);

        expect(EnrollmentLeave::query()->where('enrollment_id', $aActive->enrollmentId)->count())->toBe(2);
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($bActive->enrollmentId)->status->value)->toBe('active')->and(StudentEnrollment::query()->where('student_id', $a['student']->id)->where('is_active', true)->exists())->toBeTrue());
});
