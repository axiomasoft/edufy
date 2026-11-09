<?php

declare(strict_types=1);

use Contingent\Contracts\ExpulsionProcess;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentExpulsion;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use SchoolOrg\Tests\Support\ParentLinks;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-EXPULSION-001 closes only the selected school and its active class enrollment through named expulsion edges', function (): void {
    $a = enrollmentFixture();
    $first = activateEnrollmentFixture($a);
    $b = enrollmentFixture(student: $a['student']);
    $second = activateEnrollmentFixture($b);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $first): void {
        $process = app(ExpulsionProcess::class);
        $order = EnrollmentOrder::factory()->create(['school_id' => $a['school']->id, 'signed_by' => $a['actor']->id, 'order_type' => 'graduation']);
        $id = $process->request(['student_id' => $a['student']->id, 'enrollment_id' => $first->enrollmentId, 'basis_hint' => 'graduation'], $a['actor']->id);
        $process->fire('expulsion.take_in_review', $id, [], $a['actor']->id);
        $process->fire('expulsion.approve', $id, [], $a['actor']->id);
        $process->fire('expulsion.finalize', $id, EnrollmentOrderFixture::payload(['left_at' => now()->toDateString(), 'exit_order_id' => $order->id], edge: 'expulsion.finalize', subjectId: $id), $a['actor']->id);

        expect(SchoolEnrollment::query()->findOrFail($first->enrollmentId)->status->value)->toBe('left')
            ->and(SchoolEnrollment::query()->findOrFail($first->enrollmentId)->exit_order_id)->toBe($order->id)
            ->and(StudentEnrollment::query()->findOrFail($first->classEnrollmentId)->is_active)->toBeFalse()
            ->and(StudentEnrollment::query()->findOrFail($first->classEnrollmentId)->left_reason?->value)->toBe('graduation')
            ->and(DomainEventOutbox::query()->where('name', 'contingent.school_enrollment.closed')->count())->toBe(1);
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($second->enrollmentId)->status->value)->toBe('active'));
});

it('cancels an expulsion before finalization without changing enrollment state', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f);

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $process = app(ExpulsionProcess::class);
        $id = $process->request(['enrollment_id' => $active->enrollmentId, 'basis_hint' => 'other'], $f['actor']->id);
        $process->fire('expulsion.cancel', $id, [], $f['actor']->id);

        expect(StudentExpulsion::query()->findOrFail($id)->status->value)->toBe('cancelled')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->status->value)->toBe('active');
    });
});

it('SC-EXPULSION-002 allows a linked parent to request expulsion and closes the class as withdrawal', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    $parent = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $parent): void {
        ParentLinks::link(parentId: $parent->id, studentId: $f['student']->id);
        $process = app(ExpulsionProcess::class);
        $id = $process->request(['enrollment_id' => $active->enrollmentId, 'basis_hint' => 'parent_decision'], $parent->id);
        $process->fire('expulsion.take_in_review', $id, [], $f['actor']->id);
        $process->fire('expulsion.approve', $id, [], $f['actor']->id);
        $process->fire('expulsion.finalize', $id, EnrollmentOrderFixture::payload(['left_at' => '2026-09-15'], edge: 'expulsion.finalize', subjectId: $id), $f['actor']->id);

        expect(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->exit_basis?->value)->toBe('parent_decision')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason?->value)->toBe('withdrawal');
    });
});

it('blocks finalization while an outbound school transfer is active', function (): void {
    $a = enrollmentFixture();
    $active = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $active, $b): void {
        StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $active->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'pending_donor']);
        $process = app(ExpulsionProcess::class);
        $id = $process->request(['enrollment_id' => $active->enrollmentId, 'basis_hint' => 'other'], $a['actor']->id);
        $process->fire('expulsion.take_in_review', $id, [], $a['actor']->id);
        $process->fire('expulsion.approve', $id, [], $a['actor']->id);

        expect(fn () => $process->fire('expulsion.finalize', $id, EnrollmentOrderFixture::payload(['left_at' => '2026-09-15'], edge: 'expulsion.finalize', subjectId: $id), $a['actor']->id))->toThrow(LogicException::class);
    });
});

it('does not let a school B administrator operate a school A expulsion', function (): void {
    $a = enrollmentFixture();
    $active = activateEnrollmentFixture($a);
    $b = enrollmentFixture(student: $a['student']);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $active, $b): void {
        $process = app(ExpulsionProcess::class);
        $id = $process->request(['enrollment_id' => $active->enrollmentId, 'basis_hint' => 'other'], $a['actor']->id);

        expect(fn () => $process->fire('expulsion.take_in_review', $id, [], $b['actor']->id))->toThrow(LogicException::class);
    });
});
