<?php

declare(strict_types=1);

use Contingent\Contracts\ClassTransferProcess;
use Contingent\Contracts\EnrollmentData;
use Contingent\Contracts\SchoolMembershipReader;
use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Contingent\Tests\Support\ScriptedPlatformAdministrators;
use Contingent\Tests\Support\ScriptedTransferNotifications;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\Exceptions;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use SchoolOrg\Tests\Support\ParentLinks;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Tests\TestCase;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

beforeEach(function (): void {
    /** @var TestCase $this */
    SchoolPolicy::forEverySchool();
    // C1.1: the notifications owner is scripted at its intent command; preferences/channels are its own concern.
    ScriptedTransferNotifications::bind();
});

/** @return array{a: array{school: School, class: SchoolClass, student: User, actor: User}, b: array{school: School, class: SchoolClass, student: User, actor: User}, enrollment: EnrollmentData, id: string} */
function transferFixture(): array
{
    $a = enrollmentFixture();
    $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);
    $id = app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), actorId: $a['actor']->id);

        return $id;
    });

    return ['a' => $a, 'b' => $b, 'enrollment' => $enrollment, 'id' => $id];
}

it('Transfer AC-1 and AC-4 preserves two school episodes until completion and publishes the matrix payload', function (): void {
    $f = transferFixture();
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = $f;
    $c = enrollmentFixture(student: $a['student']);
    $parallel = activateEnrollmentFixture(fixture: $c, enrolledAt: '2026-09-01');
    $before = app(TenantContext::class)->runFor(new TenantKey('school', $c['school']->id), fn (): array => [SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(), StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal()]);
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $b, $id, $enrollment): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $transfer = StudentTransfer::query()->findOrFail($id);
        expect(SchoolEnrollment::query()->where('student_id', $a['student']->id)->whereIn('status', ['active', 'academic_leave'])->count())->toBe(1);
        expect(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->entry_basis->value)->toBe('transfer_in')
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->enrolled_at->format('Y-m-d'))->toBe('2026-09-15');
        app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')->and(SchoolEnrollment::query()->where('student_id', $a['student']->id)->whereIn('status', ['active', 'academic_leave'])->count())->toBe(1));
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('completed')
            ->and(StudentTransfer::query()->findOrFail($id)->completed_at)->not->toBeNull()
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->status->value)->toBe('active');
        $event = DomainEventOutbox::query()->where(column: 'name', operator: '=', value: 'contingent.transfer.completed')->firstOrFail()->payload;
        expect($event)->toMatchArray(['student_id' => $a['student']->id, 'transfer_id' => $id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'to_enrollment_id' => $transfer->to_enrollment_id]);
        expect(ScriptedTransferNotifications::current()->to($b['actor']->id))->toBeGreaterThan(0);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $enrollment): void {
        $closed = DomainEventOutbox::query()->where('name', 'contingent.school_enrollment.closed')->sole();
        expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('left')
            ->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->left_reason?->value)->toBe('school_transfer')
            ->and($closed->payload)->toMatchArray([
                'student_id' => $a['student']->id,
                'enrollment_id' => $enrollment->enrollmentId,
                'left_at' => '2026-09-15',
                'exit_basis' => 'transfer',
            ]);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $c['school']->id), fn () => expect([SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(), StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal()])->toBe($before));
});

it('SC-TRANSFER-003 assigns the first recipient class after completion while preserving another school class', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    $c = enrollmentFixture(student: $a['student']);
    $parallel = activateEnrollmentFixture(fixture: $c, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $id): void {
        $transfer = app(TransferProcess::class);
        $transfer->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $transfer->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
        $recipient = StudentTransfer::query()->findOrFail($id)->to_enrollment_id;

        $classEnrollmentId = app(ClassTransferProcess::class)->assignClass(
            payload: EnrollmentOrderFixture::payload(['school_enrollment_id' => $recipient, 'to_class_id' => $b['class']->id, 'enrolled_at' => '2026-09-16'], edge: 'class_transfer.assign', subjectId: null),
            actorId: $b['actor']->id,
        );

        expect(StudentEnrollment::query()->findOrFail($classEnrollmentId)->class_id)->toBe($b['class']->id)
            ->and(AuditLog::query()->where('action', 'class_transfer.assign')->where('object_id', $classEnrollmentId)->exists())->toBeTrue()
            ->and(fn () => app(ClassTransferProcess::class)->assignClass(
                payload: EnrollmentOrderFixture::payload(['school_enrollment_id' => $recipient, 'to_class_id' => $b['class']->id, 'enrolled_at' => '2026-09-16'], edge: 'class_transfer.assign', subjectId: null),
                actorId: $b['actor']->id,
            ))->toThrow(LogicException::class);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $c['school']->id), fn () => expect(StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->is_active)->toBeTrue());
});

it('notifies normalized mixed-case administrator memberships', function (): void {
    ['b' => $b, 'id' => $id] = transferFixture();
    $administrator = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $id, $administrator): void {
        SchoolStaff::factory()->create(['school_id' => $b['school']->id, 'user_id' => $administrator->id, 'position' => 'Admin', 'is_active' => true]);
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);

        expect(ScriptedTransferNotifications::current()->to($administrator->id, 'transfer.complete'))->toBeGreaterThan(0);
    });
});

it('Transfer AC-2 rejects donor acceptance and records the denied attempt', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $id): void {
        expect(fn () => app(TransferProcess::class)->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $a['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('pending_recipient')
            ->and(AuditLog::query()->where(column: 'action', operator: '=', value: 'transfer.accept.denied')->count())->toBe(1);
    });
});

it('Transfer AC-3 keeps donor memberships open when the approved coordinator has no recipient episode', function (): void {
    ['a' => $a, 'b' => $b, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $b, $enrollment): void {
        $bad = StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'approved']);
        expect(fn () => app(TransferProcess::class)->fire(edge: 'transfer.complete', transferId: $bad->id, payload: [], actorId: $b['actor']->id))->toThrow(LogicException::class);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')
        ->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->is_active)->toBeTrue()
        ->and(DomainEventOutbox::query()->where('name', 'contingent.school_enrollment.closed')->count())->toBe(0));
});

it('Transfer AC-5 rejects with a resolution note and permits a new coordinator', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.reject', transferId: $id, payload: ['resolution_note' => 'Нет мест'], actorId: $b['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('cancelled')
            ->and(StudentTransfer::query()->findOrFail($id)->resolution_note)->toBe('Нет мест');
        expect($process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $b['actor']->id))->not->toBe($id);
    });
});

it('Transfer cancel after acceptance closes only the recipient episode as other', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $to = StudentTransfer::query()->findOrFail($id)->to_enrollment_id;
        $class = StudentEnrollment::factory()->create(['student_id' => $a['student']->id, 'school_id' => $b['school']->id, 'class_id' => $b['class']->id, 'enrolled_at' => '2026-09-15']);
        $leave = EnrollmentLeave::factory()->create(['school_id' => $b['school']->id, 'enrollment_id' => $to, 'starts_at' => '2026-09-15', 'created_by' => $b['actor']->id]);
        $process->fire(edge: 'transfer.cancel', transferId: $id, payload: EnrollmentOrderFixture::payload(['left_at' => '2026-09-16'], edge: 'transfer.cancel', subjectId: $id), actorId: $a['actor']->id);
        expect(SchoolEnrollment::query()->findOrFail($to)->exit_basis?->value)->toBe('other')
            ->and(StudentEnrollment::query()->findOrFail($class->id)->is_active)->toBeFalse()
            ->and(EnrollmentLeave::query()->findOrFail($leave->id)->ended_at?->format('Y-m-d'))->toBe('2026-09-16')
            ->and(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('cancelled');
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active'));
});

it('Transfer completes academic leave and preserves the donor order reference', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $id, $enrollment): void {
        $order = EnrollmentOrder::factory()->create(['school_id' => $a['school']->id, 'signed_by' => $a['actor']->id, 'order_type' => 'expulsion_by_transfer']);
        StudentTransfer::query()->whereKey($id)->update(['exit_order_id' => $order->id]);
        EnrollmentFixture::run(fn () => SchoolEnrollment::query()->whereKey($enrollment->enrollmentId)->update(['status' => 'academic_leave']));
        EnrollmentLeave::factory()->create(['school_id' => $a['school']->id, 'enrollment_id' => $enrollment->enrollmentId, 'starts_at' => '2026-09-05', 'created_by' => $a['actor']->id]);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $id): void {
        app(TransferProcess::class)->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        app(TransferProcess::class)->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect(EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $enrollment->enrollmentId)->firstOrFail()->ended_at?->format('Y-m-d'))->toBe('2026-09-15')->and(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->exit_order_id)->not->toBeNull());
});

it('SC-TRANSFER-008 supports an external donor without closing any platform donor', function (): void {
    $b = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $b['student']->id, 'from_school_id' => null, 'to_school_id' => $b['school']->id], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.submit_external_donor', transferId: $id, payload: [], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload(['enrolled_at' => '2026-09-15'], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
        $transfer = StudentTransfer::query()->findOrFail($id);
        expect($transfer->status->value)->toBe('completed')
            ->and($transfer->from_enrollment_id)->toBeNull()
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->entry_basis->value)->toBe('transfer_in')
            ->and(SchoolEnrollment::query()->where('student_id', $b['student']->id)->count())->toBe(1);
    });
});

it('SC-TRANSFER-009 supports outbound completion and creates no recipient enrollment', function (): void {
    $a = enrollmentFixture();
    $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $enrollment): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null, 'reason' => 'Перевод во внешнюю школу'], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.donor_release_outbound', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release_outbound', subjectId: $id), actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $a['actor']->id);
        $transfer = StudentTransfer::query()->findOrFail($id);
        expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->exit_basis?->value)->toBe('transfer')
            ->and($transfer->status->value)->toBe('completed')
            ->and($transfer->to_enrollment_id)->toBeNull()
            ->and(SchoolEnrollment::query()->where('student_id', $a['student']->id)->count())->toBe(1);
    });
});

it('Transfer rejects duplicate active requests and allows a verified parent to initiate and cancel', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    $parent = User::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b, $id, $parent): void {
        $process = app(TransferProcess::class);
        expect(fn () => $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.cancel', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.cancel', subjectId: $id), actorId: $a['actor']->id);
        ParentLinks::link(parentId: $parent->id, studentId: $a['student']->id);
        $newId = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $parent->id);
        $process->fire(edge: 'transfer.cancel', transferId: $newId, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.cancel', subjectId: $newId), actorId: $parent->id);
        expect(StudentTransfer::query()->findOrFail($newId)->status->value)->toBe('cancelled');
    });
});

it('Transfer fails closed on the platform fallback while Identity has no administrator handler', function (): void {
    ['a' => $a, 'b' => $b, 'enrollment' => $enrollment] = transferFixture();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b, $enrollment, $platform): void {
        $pending = StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'pending_donor']);
        expect(fn () => app(TransferProcess::class)->fire(edge: 'transfer.donor_release', transferId: $pending->id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $pending->id), actorId: $platform->id))
            ->toThrow(CapabilityUnavailable::class, 'identity.account_reader.is_platform_administrator');
        expect(StudentTransfer::query()->findOrFail($pending->id)->status->value)->toBe('pending_donor');
    });
});

it('Transfer uses the platform fallback only for donor release', function (): void {
    ['a' => $a, 'b' => $b, 'enrollment' => $enrollment] = transferFixture();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    ScriptedPlatformAdministrators::bind($platform->id);
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b, $enrollment, $platform): void {
        $pending = StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'pending_donor']);
        app(TransferProcess::class)->fire(edge: 'transfer.donor_release', transferId: $pending->id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $pending->id), actorId: $platform->id);
        expect(StudentTransfer::query()->findOrFail($pending->id)->status->value)->toBe('pending_recipient');
    });
});

it('Transfer rolls back every completion write and its outbox events when a later class closure fails', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($enrollment->classEnrollmentId)->update(['enrolled_at' => '2026-09-16'])));
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $b['actor']->id);
        $count = count(ScriptedTransferNotifications::current()->intents);
        expect(fn () => $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('approved')
            ->and(DomainEventOutbox::query()->where('name', 'contingent.transfer.completed')->count())->toBe(0)
            ->and(ScriptedTransferNotifications::current()->intents)->toHaveCount($count);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')
        ->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->is_active)->toBeTrue()
        ->and(DomainEventOutbox::query()->where('name', 'contingent.school_enrollment.closed')->count())->toBe(0));
});

it('Transfer notifies a parent who loses the last platform school during outbound completion', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    $parent = User::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $parent): void {
        ParentLinks::link(parentId: $parent->id, studentId: $a['student']->id);
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null, 'reason' => 'Внешняя школа №2'], actorId: $parent->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $parent->id);
        $process->fire(edge: 'transfer.donor_release_outbound', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release_outbound', subjectId: $id), actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $a['actor']->id);
        expect(app(SchoolMembershipReader::class)->schoolIds($parent->id))->toBe([])
            ->and(ScriptedTransferNotifications::current()->to($parent->id, 'transfer.complete'))->toBe(1);
    });
});

it('Transfer denies the platform fallback acceptance and secretary completion', function (): void {
    ['b' => $b, 'id' => $id] = transferFixture();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    $secretary = User::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $id, $platform, $secretary): void {
        SchoolStaff::factory()->create(['school_id' => $b['school']->id, 'user_id' => $secretary->id, 'position' => 'secretary']);
        $process = app(TransferProcess::class);
        expect(fn () => $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $platform->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $id), actorId: $secretary->id);
        expect(fn () => $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $secretary->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
    });
});

it('Transfer refuses outbound initiation without a declared external recipient', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a): void {
        expect(fn () => app(TransferProcess::class)->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null], actorId: $a['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->where('student_id', $a['student']->id)->count())->toBe(0);
    });
});

it('Transfer commits the donor release and reports an intent the notifications owner refuses after commit', function (): void {
    // C1.1: notification delivery left the school transaction (notifications.intents.submit after commit); the owner's
    // refusal cannot undo the school fact, it is reported instead (formerly: missing channel driver rolled back).
    Exceptions::fake();
    ['a' => $a, 'b' => $b, 'id' => $oldId] = transferFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => app(TransferProcess::class)->fire(edge: 'transfer.cancel', transferId: $oldId, payload: EnrollmentOrderFixture::payload([], edge: 'transfer.cancel', subjectId: $oldId), actorId: $a['actor']->id));
    $owner = ScriptedTransferNotifications::current();
    $count = count($owner->intents);
    $owner->refuse = true;
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), actorId: $a['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->not->toBe('pending_donor')
            ->and(StudentTransfer::query()->findOrFail($id)->agreed_exit_date)->not->toBeNull();
    });
    expect($owner->intents)->toHaveCount($count);
    Exceptions::assertReported(CapabilityUnavailable::class);
});
