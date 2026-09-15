<?php

declare(strict_types=1);

use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\ParentLink;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Database\Seeders\DatabaseSeeder;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use Tests\Support\EnrollmentFixture;

require_once __DIR__.'/../../../../Modules/Contingent/tests/Feature/Enrollment/bootstrap.php';

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
    User::created(function (User $user): void {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create(['user_id' => $user->id, 'category' => 'enrollment', 'channel' => $channel, 'is_enabled' => $channel === NotificationChannel::InApp]);
        }
    });
});

function transferFixture(): array
{
    $a = enrollmentFixture();
    $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);
    $id = app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $b): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $a['actor']->id);

        return $id;
    });

    return ['a' => $a, 'b' => $b, 'enrollment' => $enrollment, 'id' => $id];
}

it('Transfer AC-1 and AC-4 preserves two school episodes until completion and publishes the matrix payload', function (): void {
    $f = transferFixture();
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = $f;
    $c = enrollmentFixture(student: $a['student']);
    $parallel = activateEnrollmentFixture(fixture: $c, enrolledAt: '2026-09-01');
    $before = app(TenantContext::class)->runForSchool(schoolId: $c['school']->id, operation: fn (): array => [SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(), StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal()]);
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($a, $b, $id, $enrollment): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $b['actor']->id);
        $transfer = StudentTransfer::query()->findOrFail($id);
        expect(SchoolEnrollment::query()->where('student_id', $a['student']->id)->whereIn('status', ['active', 'academic_leave'])->count())->toBe(1);
        expect(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->entry_basis->value)->toBe('transfer_in')
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->enrolled_at->format('Y-m-d'))->toBe('2026-09-15');
        app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')->and(SchoolEnrollment::query()->where('student_id', $a['student']->id)->whereIn('status', ['active', 'academic_leave'])->count())->toBe(1));
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('completed')
            ->and(StudentTransfer::query()->findOrFail($id)->completed_at)->not->toBeNull()
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->status->value)->toBe('active');
        $event = DomainEventOutbox::query()->where(column: 'name', operator: '=', value: 'contingent.transfer.completed')->firstOrFail()->payload;
        expect($event)->toMatchArray(['student_id' => $a['student']->id, 'transfer_id' => $id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'to_enrollment_id' => $transfer->to_enrollment_id]);
        expect(Notification::query()->where(column: 'category', operator: '=', value: 'enrollment')->where(column: 'notifiable_id', operator: '=', value: $b['actor']->id)->count())->toBeGreaterThan(0);
    });
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($enrollment): void {
        expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('left')
            ->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->left_reason->value)->toBe('school_transfer');
    });
    app(TenantContext::class)->runForSchool(schoolId: $c['school']->id, operation: fn () => expect([SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(), StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal()])->toBe($before));
});

it('notifies normalized mixed-case administrator memberships', function (): void {
    ['b' => $b, 'id' => $id] = transferFixture();
    $administrator = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($b, $id, $administrator): void {
        SchoolStaff::factory()->create(['school_id' => $b['school']->id, 'user_id' => $administrator->id, 'position' => 'Admin', 'is_active' => true]);
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);

        expect(Notification::query()->where('notifiable_id', $administrator->id)->get()->contains(fn (Notification $notification): bool => $notification->data['edge'] === 'transfer.complete'))->toBeTrue();
    });
});

it('Transfer AC-2 rejects donor acceptance and records the denied attempt', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($a, $id): void {
        expect(fn () => app(TransferProcess::class)->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $a['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('pending_recipient')
            ->and(AuditLog::query()->where(column: 'action', operator: '=', value: 'transfer.accept.denied')->count())->toBe(1);
    });
});

it('Transfer AC-3 keeps donor memberships open when the approved coordinator has no recipient episode', function (): void {
    ['a' => $a, 'b' => $b, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($a, $b, $enrollment): void {
        $bad = StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'approved']);
        expect(fn () => app(TransferProcess::class)->fire(edge: 'transfer.complete', transferId: $bad->id, payload: [], actorId: $b['actor']->id))->toThrow(LogicException::class);
    });
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->is_active)->toBeTrue());
});

it('Transfer AC-5 rejects with a resolution note and permits a new coordinator', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($a, $b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.reject', transferId: $id, payload: ['resolution_note' => 'Нет мест'], actorId: $b['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('cancelled')
            ->and(StudentTransfer::query()->findOrFail($id)->resolution_note)->toBe('Нет мест');
        expect($process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $b['actor']->id))->not->toBe($id);
    });
});

it('Transfer cancel after acceptance closes only the recipient episode as other', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($a, $b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $b['actor']->id);
        $to = StudentTransfer::query()->findOrFail($id)->to_enrollment_id;
        $class = StudentEnrollment::factory()->create(['student_id' => $a['student']->id, 'school_id' => $b['school']->id, 'class_id' => $b['class']->id, 'enrolled_at' => '2026-09-15']);
        $leave = EnrollmentLeave::factory()->create(['school_id' => $b['school']->id, 'enrollment_id' => $to, 'starts_at' => '2026-09-15', 'created_by' => $b['actor']->id]);
        $process->fire(edge: 'transfer.cancel', transferId: $id, payload: ['left_at' => '2026-09-16'], actorId: $a['actor']->id);
        expect(SchoolEnrollment::query()->findOrFail($to)->exit_basis->value)->toBe('other')
            ->and(StudentEnrollment::query()->findOrFail($class->id)->is_active)->toBeFalse()
            ->and(EnrollmentLeave::query()->findOrFail($leave->id)->ended_at->format('Y-m-d'))->toBe('2026-09-16')
            ->and(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('cancelled');
    });
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active'));
});

it('Transfer completes academic leave and preserves the donor order reference', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $id, $enrollment): void {
        $order = EnrollmentOrder::factory()->create(['school_id' => $a['school']->id, 'signed_by' => $a['actor']->id, 'order_type' => 'expulsion_by_transfer']);
        StudentTransfer::query()->whereKey($id)->update(['exit_order_id' => $order->id]);
        EnrollmentFixture::run(fn () => SchoolEnrollment::query()->whereKey($enrollment->enrollmentId)->update(['status' => 'academic_leave']));
        EnrollmentLeave::factory()->create(['school_id' => $a['school']->id, 'enrollment_id' => $enrollment->enrollmentId, 'starts_at' => '2026-09-05', 'created_by' => $a['actor']->id]);
    });
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($b, $id): void {
        app(TransferProcess::class)->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $b['actor']->id);
        app(TransferProcess::class)->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
    });
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => expect(EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $enrollment->enrollmentId)->firstOrFail()->ended_at->format('Y-m-d'))->toBe('2026-09-15')->and(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->exit_order_id)->not->toBeNull());
});

it('Transfer supports an external donor without closing any platform donor', function (): void {
    $b = enrollmentFixture();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($b): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $b['student']->id, 'from_school_id' => null, 'to_school_id' => $b['school']->id], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.submit_external_donor', transferId: $id, payload: [], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: ['enrolled_at' => '2026-09-15'], actorId: $b['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('completed')
            ->and(StudentTransfer::query()->findOrFail($id)->from_enrollment_id)->toBeNull();
    });
});

it('Transfer supports outbound completion and requires a donor admin', function (): void {
    $a = enrollmentFixture();
    $enrollment = activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $enrollment): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null, 'reason' => 'Перевод во внешнюю школу'], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.donor_release_outbound', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $a['actor']->id);
        expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->exit_basis->value)->toBe('transfer');
    });
});

it('Transfer rejects duplicate active requests and allows a verified parent to initiate and cancel', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id] = transferFixture();
    $parent = User::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $b, $id, $parent): void {
        $process = app(TransferProcess::class);
        expect(fn () => $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.cancel', transferId: $id, payload: [], actorId: $a['actor']->id);
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $a['student']->id]);
        $newId = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $parent->id);
        $process->fire(edge: 'transfer.cancel', transferId: $newId, payload: [], actorId: $parent->id);
        expect(StudentTransfer::query()->findOrFail($newId)->status->value)->toBe('cancelled');
    });
});

it('Transfer uses the platform fallback only for donor release', function (): void {
    ['a' => $a, 'b' => $b, 'enrollment' => $enrollment] = transferFixture();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $b, $enrollment, $platform): void {
        $pending = StudentTransfer::factory()->create(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id, 'from_enrollment_id' => $enrollment->enrollmentId, 'initiated_by' => $a['actor']->id, 'status' => 'pending_donor']);
        app(TransferProcess::class)->fire(edge: 'transfer.donor_release', transferId: $pending->id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $platform->id);
        expect(StudentTransfer::query()->findOrFail($pending->id)->status->value)->toBe('pending_recipient');
    });
});

it('Transfer rolls back every completion write and its outbox event when a later class closure fails', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $id, 'enrollment' => $enrollment] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($enrollment->classEnrollmentId)->update(['enrolled_at' => '2026-09-16'])));
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($b, $id): void {
        $process = app(TransferProcess::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $b['actor']->id);
        $count = Notification::query()->count();
        expect(fn () => $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('approved')
            ->and(DomainEventOutbox::query()->where('name', 'contingent.transfer.completed')->count())->toBe(0)
            ->and(Notification::query()->count())->toBe($count);
    });
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->status->value)->toBe('active')->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->is_active)->toBeTrue());
});

it('Transfer notifies a parent who loses the last platform school during outbound completion', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    $parent = User::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $parent): void {
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $a['student']->id]);
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null, 'reason' => 'Внешняя школа №2'], actorId: $parent->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $parent->id);
        $process->fire(edge: 'transfer.donor_release_outbound', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $a['actor']->id);
        expect(app(SchoolMembershipReader::class)->schoolIds($parent->id))->toBe([])
            ->and(Notification::query()->where('notifiable_id', $parent->id)->get()->filter(fn (Notification $notification): bool => $notification->data['edge'] === 'transfer.complete')->count())->toBe(1);
    });
});

it('Transfer denies the platform fallback acceptance and secretary completion', function (): void {
    ['b' => $b, 'id' => $id] = transferFixture();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    $secretary = User::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: function () use ($b, $id, $platform, $secretary): void {
        SchoolStaff::factory()->create(['school_id' => $b['school']->id, 'user_id' => $secretary->id, 'position' => 'secretary']);
        $process = app(TransferProcess::class);
        expect(fn () => $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $platform->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.accept', transferId: $id, payload: [], actorId: $secretary->id);
        expect(fn () => $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $secretary->id))->toThrow(LogicException::class);
        $process->fire(edge: 'transfer.complete', transferId: $id, payload: [], actorId: $b['actor']->id);
    });
});

it('Transfer refuses outbound initiation without a declared external recipient', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a): void {
        expect(fn () => app(TransferProcess::class)->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => null], actorId: $a['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->where('student_id', $a['student']->id)->count())->toBe(0);
    });
});

it('Transfer keeps donor release uncommitted when an enabled channel has no configured driver', function (): void {
    ['a' => $a, 'b' => $b, 'id' => $oldId] = transferFixture();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: fn () => app(TransferProcess::class)->fire(edge: 'transfer.cancel', transferId: $oldId, payload: [], actorId: $a['actor']->id));
    $count = app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: fn (): int => Notification::query()->count());
    NotificationPreference::query()->where('user_id', $b['actor']->id)->delete();
    app(TenantContext::class)->runForSchool(schoolId: $a['school']->id, operation: function () use ($a, $b): void {
        $process = app(TransferProcess::class);
        $id = $process->initiate(payload: ['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], actorId: $a['actor']->id);
        $process->fire(edge: 'transfer.submit', transferId: $id, payload: [], actorId: $a['actor']->id);
        expect(fn () => $process->fire(edge: 'transfer.donor_release', transferId: $id, payload: ['agreed_exit_date' => '2026-09-15'], actorId: $a['actor']->id))->toThrow(LogicException::class);
        expect(StudentTransfer::query()->findOrFail($id)->status->value)->toBe('pending_donor')
            ->and(StudentTransfer::query()->findOrFail($id)->agreed_exit_date)->toBeNull();
    });
    app(TenantContext::class)->runForSchool(schoolId: $b['school']->id, operation: fn () => expect(Notification::query()->count())->toBe($count));
});
