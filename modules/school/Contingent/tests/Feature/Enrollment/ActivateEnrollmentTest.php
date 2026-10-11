<?php

declare(strict_types=1);

use Contingent\Application\Enrollment\ActivateEnrollment;
use Contingent\Contracts\EnrollmentException;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolContextResolver;
use Identity\Database\Factories\UserRecords;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Database\Factories\SiteRecords;
use Showcase\Domain\Models\EnrollmentRequest;
use Tests\Support\EnrollmentFixture;

require_once __DIR__.'/bootstrap.php';

it('activate creates matching school and class grains with atomic audit and registered outbox event', function (): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture($f);
    expect($result->entryBasis)->toBe('initial')->and($result->classEnrollmentId)->not->toBeNull();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $result): void {
        $school = SchoolEnrollment::query()->findOrFail($result->enrollmentId);
        $class = StudentEnrollment::query()->findOrFail($result->classEnrollmentId);
        expect($school->school_id)->toBe($class->school_id)->toBe($f['school']->id)
            ->and($school->status->value)->toBe('active')->and($class->is_active)->toBeTrue();
        $audit = AuditLog::query()->where('action', 'enrollment.activate')->firstOrFail();
        expect($audit->object_id)->toBe($school->id)->and($audit->actor_id)->toBe($f['actor']->id);
        $outbox = DomainEventOutbox::query()->firstOrFail();
        $envelope = $outbox->payload;
        expect($outbox->school_id)->toBe($f['school']->id)
            ->and($outbox->name)->toBe('contingent.enrollment.activated')
            ->and(['type' => $outbox->actor_type, 'id' => $outbox->actor_id])->toBe(['type' => 'user', 'id' => $f['actor']->id])
            ->and($envelope)->toEqual(['enrollment_id' => $school->id, 'student_id' => $f['student']->id, 'education_form' => 'full_time', 'entry_basis' => 'initial', 'class_enrollment_id' => $class->id]);
    });
});
it('activate rejects a repeated pair with machine reason and allows the same student in another school', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture($a);
    try {
        activateEnrollmentFixture($a);
        expect(true)->toBeFalse();
    } catch (EnrollmentException $e) {
        expect($e->reason)->toBe('active-school-enrollment-exists');
    }
    $b = enrollmentFixture(student: $a['student']);
    expect(activateEnrollmentFixture($b)->schoolId)->toBe($b['school']->id);
});
it('activate creates family and self education school grains without a class grain', function (string $form): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture(fixture: $f, form: $form);
    expect($result->classEnrollmentId)->toBeNull();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function (): void {
        expect(SchoolEnrollment::query()->count())->toBe(1)->and(StudentEnrollment::query()->count())->toBe(0);
    });
})->with(['family', 'self_education']);
it('activate determines re enrollment from a closed episode and creates a new episode', function (): void {
    $f = enrollmentFixture();
    $first = activateEnrollmentFixture(fixture: $f, enrolledAt: now()->subMonth()->toDateString());
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn () => EnrollmentFixture::run(function () use ($first): void {
        SchoolEnrollment::query()->whereKey($first->enrollmentId)->update(['status' => 'left', 'left_at' => now()->subDay()->toDateString(), 'exit_basis' => 'parent_decision']);
        StudentEnrollment::query()->whereKey($first->classEnrollmentId)->update(['is_active' => false, 'left_at' => now()->subDay()->toDateString(), 'left_reason' => 'withdrawal']);
    }));
    $second = activateEnrollmentFixture($f);
    expect($second->entryBasis)->toBe('re_enrollment')->and($second->enrollmentId)->not->toBe($first->enrollmentId);
});
it('activate rollback removes both grains audit and outbox on an outer transaction failure', function (): void {
    $f = enrollmentFixture();
    try {
        DB::transaction(function () use ($f): void {
            activateEnrollmentFixture($f);
            throw new RuntimeException('rollback fixture');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('rollback fixture');
    }
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function (): void {
        expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0)
            ->and(DomainEventOutbox::query()->count())->toBe(0)->and(AuditLog::query()->count())->toBe(0);
    });
});
it('activate rolls back action and outbox when audit persistence fails', function (): void {
    $f = enrollmentFixture();
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andThrow(new RuntimeException('audit unavailable'));
    app()->instance(AuditPort::class, $audit);
    app()->forgetScopedInstances();
    app()->instance(AuditPort::class, $audit);
    expect(fn () => activateEnrollmentFixture($f))->toThrow(RuntimeException::class, 'audit unavailable');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function (): void {
        expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0)->and(DomainEventOutbox::query()->count())->toBe(0);
    });
});
it('activate rolls back both grains when outbox publication fails', function (): void {
    $f = enrollmentFixture();
    $bus = Mockery::mock(EventBus::class);
    $bus->shouldReceive('publish')->once()->andThrow(new RuntimeException('outbox unavailable'));
    app()->instance(EventBus::class, $bus);
    expect(fn () => activateEnrollmentFixture($f))->toThrow(RuntimeException::class, 'outbox unavailable');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function (): void {
        expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0)->and(AuditLog::query()->count())->toBe(0);
    });
});
it('activate denies actors without an active admin or secretary role in the same school', function (string $position): void {
    $f = enrollmentFixture(position: $position);
    expect(fn () => activateEnrollmentFixture($f))->toThrow(EnrollmentException::class, 'enrollment-policy-denied');
})->with(['teacher', 'director', 'methodist']);
it('activate permits the secretary role', function (): void {
    expect(activateEnrollmentFixture(enrollmentFixture(position: 'secretary'))->entryBasis)->toBe('initial');
});
it('activate denies foreign school admins and refuses implicit or platform context', function (): void {
    $a = enrollmentFixture();
    $b = enrollmentFixture();
    $call = fn () => app(EnrollmentService::class)->activate(studentId: $a['student']->id, schoolId: $a['school']->id, educationForm: 'full_time', enrolledAt: now()->toDateString(), actorId: $b['actor']->id, classId: $a['class']->id);
    expect($call)->toThrow(LogicException::class);
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => expect($call)->toThrow(EnrollmentException::class, 'enrollment-policy-denied'));
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: fn () => expect($call)->toThrow(LogicException::class));
});
it('activate validates student, form, date, class and deferred order without any writes', function (string $field, mixed $value, string $reason): void {
    $f = enrollmentFixture();
    $payload = ['studentId' => $f['student']->id, 'schoolId' => $f['school']->id, 'educationForm' => 'full_time', 'enrolledAt' => now()->toDateString(), 'actorId' => $f['actor']->id, 'classId' => $f['class']->id];
    $payload[$field] = $value;
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($payload, $reason): void {
        foreach (['studentId', 'schoolId', 'educationForm', 'enrolledAt', 'actorId'] as $requiredKey) {
            if (! is_string($payload[$requiredKey] ?? null)) {
                throw new LogicException('Enrollment validation fixture requires string fields.');
            }
        }
        $classId = $payload['classId'] ?? null;
        $entryOrderId = $payload['entryOrderId'] ?? null;
        expect(fn () => app(EnrollmentService::class)->activate(
            studentId: $payload['studentId'],
            schoolId: $payload['schoolId'],
            educationForm: $payload['educationForm'],
            enrolledAt: $payload['enrolledAt'],
            actorId: $payload['actorId'],
            classId: is_string($classId) ? $classId : null,
            entryOrderId: is_string($entryOrderId) ? $entryOrderId : null,
        ))->toThrow(EnrollmentException::class, $reason);
        expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0);
    });
})->with([
    ['studentId', 'invalid', 'student-account-not-found'],
    ['studentId', '00000000-0000-7000-8000-000000000001', 'student-account-not-found'],
    ['educationForm', 'invalid', 'education-form-invalid'],
    ['enrolledAt', '2026-02-30', 'enrollment-date-invalid'],
    ['enrolledAt', '2099-01-01', 'enrollment-date-invalid'],
    ['classId', null, 'class-required'],
    ['classId', '00000000-0000-7000-8000-000000000001', 'class-not-in-school'],
    ['entryOrderId', '00000000-0000-7000-8000-000000000001', 'enrollment-order-unavailable'],
]);
it('inv95 denies model query raw SQL and direct Action writes outside the named edge', function (): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture($f);
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $result): void {
        expect(fn () => SchoolEnrollment::query()->create(['student_id' => $f['student']->id, 'school_id' => $f['school']->id, 'enrolled_at' => now()->toDateString()]))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => app(ActivateEnrollment::class)->persist(payload: ['school_id' => $f['school']->id, 'student_id' => UserRecords::create()->id, 'education_form' => 'family', 'class_id' => null, 'enrolled_at' => now()->toDateString()], actorId: $f['actor']->id))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => SchoolEnrollment::query()->whereKey($result->enrollmentId)->update(['status' => 'academic_leave']))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => DB::update(query: 'UPDATE "idt_school_enrollments" SET "status" = ? WHERE "school_id" = ? AND "id" = ?', bindings: ['academic_leave', $f['school']->id, $result->enrollmentId]))->toThrow(LogicException::class);
        $model = SchoolEnrollment::query()->findOrFail($result->enrollmentId);
        expect(fn () => $model->update(['status' => 'academic_leave']))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => StudentEnrollment::query()->whereKey($result->classEnrollmentId)->update(['is_active' => false]))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => $model->delete())->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
    });
});

it('inv95 rejects MERGE COPY and TRUNCATE before PostgreSQL executes them', function (): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture($f);
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($result): void {
        expect(fn () => DB::statement('MERGE INTO idt_school_enrollments e USING (VALUES (?::uuid)) s(id) ON e.id=s.id WHEN MATCHED THEN UPDATE SET status = ?', [$result->enrollmentId, 'academic_leave']))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => DB::statement('MERGE INTO ONLY "public"."idt_school_enrollments" e USING (VALUES (?::uuid)) s(id) ON e.id=s.id WHEN MATCHED THEN UPDATE SET status = ?', [$result->enrollmentId, 'academic_leave']))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => DB::statement('TRUNCATE TABLE idt_student_enrollments'))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(fn () => DB::statement("COPY idt_school_enrollments FROM '/nonexistent.csv'"))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(SchoolEnrollment::query()->findOrFail($result->enrollmentId)->status->value)->toBe('active');
        expect(StudentEnrollment::query()->count())->toBe(1);
    });
});

it('inv95 rejects calling activation Action from a different creation edge with permissive checks', function (): void {
    $f = enrollmentFixture(position: 'teacher');
    app(StateMachinePort::class)->registerCreation(subjectType: 'enrollment', edge: 'enrollment.bypass', transitionFactory: fn () => new NamedCreationTransition(name: 'enrollment.bypass', from: 'approved', to: 'enrolled', guard: fn () => true, policy: fn () => true, action: app(ActivateEnrollment::class)->persist(...)));
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
        expect(fn () => app(StateMachinePort::class)->create(edge: 'enrollment.bypass', subjectType: 'enrollment', payload: ['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'education_form' => 'full_time', 'class_id' => $f['class']->id, 'enrolled_at' => now()->toDateString()], actorId: $f['actor']->id))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(SchoolEnrollment::query()->count())->toBe(0)->and(StudentEnrollment::query()->count())->toBe(0)->and(AuditLog::query()->count())->toBe(0)->and(DomainEventOutbox::query()->count())->toBe(0);
    });
});

it('activates enrollment after a public showcase request reaches approved through review supplementation', function (): void {
    $f = enrollmentFixture();

    app(SchoolContextResolver::class)->runForSchool(
        userId: $f['actor']->id,
        schoolId: $f['school']->id,
        operation: function () use ($f): void {
            $site = SiteRecords::create([
                'school_id' => $f['school']->id,
                'is_published' => true,
                'published_at' => now(),
            ]);
            $writer = app(ShowcaseWriter::class);
            $requestId = $writer->submitRequest(
                siteId: $site->id,
                parentName: 'Parent',
                phone: '+79990001122',
                studentUserId: $f['student']->id,
            );
            $writer->takeInReview(requestId: $requestId, actorId: $f['actor']->id);
            $writer->supplementChildGrade(requestId: $requestId, actorId: $f['actor']->id, childGrade: 6);
            $writer->approve(requestId: $requestId, actorId: $f['actor']->id);
            $writer->activate(
                requestId: $requestId,
                studentId: $f['student']->id,
                educationForm: 'full_time',
                enrolledAt: now()->toDateString(),
                actorId: $f['actor']->id,
                classId: $f['class']->id,
                entryOrderId: EnrollmentOrder::factory()->create(['school_id' => $f['school']->id])->id,
            );

            $request = EnrollmentRequest::query()->findOrFail($requestId);
            expect($request->status->value)->toBe('enrolled')
                ->and(SchoolEnrollment::query()->where('student_id', $f['student']->id)->count())->toBe(1);
        },
    );
});
