<?php

declare(strict_types=1);

use Contingent\Application\Ports\Notifications\NotificationChannel;
use Contingent\Contracts\ClassTransferProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationPreference;
use SchoolOrg\Domain\Models\SchoolClass;

require_once dirname(__DIR__, 5).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('INV111 requires a registry identity at activation and persists it for both enrollment grains', function (): void {
    $f = enrollmentFixture();
    $other = enrollmentFixture();
    $foreign = app(TenantContext::class)->runFor(new TenantKey('school', $other['school']->id), fn () => EnrollmentOrder::factory()->create(['school_id' => $other['school']->id]));
    app(SchoolContextResolver::class)->runForSchool($f['actor']->id, $f['school']->id, function () use ($f, $foreign): void {
        $activate = fn (?string $orderId) => app(EnrollmentService::class)->activate(studentId: $f['student']->id, schoolId: $f['school']->id, educationForm: 'full_time', enrolledAt: '2026-09-01', actorId: $f['actor']->id, classId: $f['class']->id, entryOrderId: $orderId);
        foreach ([null, 'order number 42', $foreign->id] as $invalid) {
            expect(fn () => $activate($invalid))->toThrow(LogicException::class);
            expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0);
        }
        $order = EnrollmentOrder::factory()->create(['school_id' => $f['school']->id, 'signed_by' => $f['actor']->id]);
        $enrollment = $activate($order->id);
        expect(SchoolEnrollment::query()->findOrFail($enrollment->enrollmentId)->entry_order_id)->toBe($order->id)
            ->and(StudentEnrollment::query()->findOrFail($enrollment->classEnrollmentId)->entry_order_id)->toBe($order->id);
        foreach ([new SchoolEnrollment, new StudentEnrollment] as $model) {
            /** @var list<string> $columns */
            $columns = Schema::getColumnListing($model->getTable());
            expect($columns)->toContain('entry_order_id', 'exit_order_id');
            foreach ($columns as $column) {
                expect(str_ends_with($column, '_order_ref'))->toBeFalse();
            }
        }
    });
});

it('INV111 class movement atomically requires orders for both closure and opening', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $target = SchoolClass::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'name' => '7B']);
        $process = app(ClassTransferProcess::class);
        $id = $process->request(['from_class_enrollment_id' => $active->classEnrollmentId, 'to_class_id' => $target->id], $f['actor']->id);
        $process->fire('class_transfer.approve', $id, [], $f['actor']->id);
        $order = EnrollmentOrder::factory()->create(['school_id' => $f['school']->id, 'order_type' => 'class_transfer']);
        foreach ([[], ['exit_order_id' => $order->id], ['entry_order_id' => $order->id]] as $missing) {
            expect(fn () => $process->fire('class_transfer.execute', $id, ['enrolled_at' => '2026-09-15', ...$missing], $f['actor']->id))->toThrow(LogicException::class);
            expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeTrue()
                ->and(StudentEnrollment::query()->where('class_id', $target->id)->count())->toBe(0);
        }
        $process->fire('class_transfer.execute', $id, ['enrolled_at' => '2026-09-15', 'order_id' => $order->id], $f['actor']->id);
        expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->exit_order_id)->toBe($order->id)
            ->and(StudentEnrollment::query()->where('class_id', $target->id)->firstOrFail()->entry_order_id)->toBe($order->id);
    });
});

it('INV111 school transfer requires recipient and donor registry orders and closes both grains', function (): void {
    User::created(function (User $user): void {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create(['user_id' => $user->id, 'category' => 'enrollment', 'channel' => $channel, 'is_enabled' => $channel === NotificationChannel::InApp]);
        }
    });
    $a = enrollmentFixture();
    $b = enrollmentFixture(student: $a['student']);
    $active = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    [$id, $exitId] = app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $b): array {
        $process = app(TransferProcess::class);
        $id = $process->initiate(['student_id' => $a['student']->id, 'from_school_id' => $a['school']->id, 'to_school_id' => $b['school']->id], $a['actor']->id);
        $process->fire('transfer.submit', $id, [], $a['actor']->id);
        expect(fn () => $process->fire('transfer.donor_release', $id, ['agreed_exit_date' => '2026-09-15'], $a['actor']->id))->toThrow(LogicException::class);
        $order = EnrollmentOrder::factory()->create(['school_id' => $a['school']->id, 'order_type' => 'expulsion_by_transfer']);
        $process->fire('transfer.donor_release', $id, ['agreed_exit_date' => '2026-09-15', 'exit_order_id' => $order->id], $a['actor']->id);

        return [$id, $order->id];
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($a, $b, $id): void {
        $process = app(TransferProcess::class);
        expect(fn () => $process->fire('transfer.accept', $id, [], $b['actor']->id))->toThrow(LogicException::class);
        expect(SchoolEnrollment::query()->where('student_id', $a['student']->id)->count())->toBe(0);
        $entry = EnrollmentOrder::factory()->create(['school_id' => $b['school']->id, 'order_type' => 'admission_by_transfer']);
        $process->fire('transfer.accept', $id, ['entry_order_id' => $entry->id], $b['actor']->id);
        expect(SchoolEnrollment::query()->where('student_id', $a['student']->id)->firstOrFail()->entry_order_id)->toBe($entry->id);
        $process->fire('transfer.complete', $id, [], $b['actor']->id);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($active, $exitId): void {
        expect(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->exit_order_id)->toBe($exitId)
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->exit_order_id)->toBe($exitId);
    });
});
