<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;
use Showcase\Application\Ports\School\EnrollmentData;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app()->forgetInstance(EnrollmentService::class);
});

function withShowcaseSchool(callable $callback): void
{
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $callback): void {
        $admin = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $admin->id, 'position' => 'admin', 'is_active' => true]);
        $site = Site::factory()->create([
            'school_id' => $school->id,
            'is_published' => true,
            'published_at' => now(),
        ]);

        $callback($school, $admin, $site);
    });
}

it('rejects anonymous requests against unpublished sites', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $site = Site::factory()->create(['school_id' => $school->id, 'is_published' => false]);

        expect(fn () => app(ShowcaseWriter::class)->submitRequest(
            siteId: $site->id,
            parentName: 'Parent',
            phone: '+79990001122',
        ))->toThrow(LogicException::class, 'Guard отклонил создание.');
    });
});

it('rejects approval without child grade', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);

        expect(fn () => $writer->approve(requestId: $requestId, actorId: $admin->id))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('approves a public request after child grade is recorded at take in review', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id, childGrade: 5);
        $writer->approve(requestId: $requestId, actorId: $admin->id);

        $request = EnrollmentRequest::query()->findOrFail($requestId);
        expect($request->status)->toBe(EnrollmentRequestStatus::Approved)
            ->and($request->child_grade)->toBe(5);
    });
});

it('approves a public request after supplementing child grade during review', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->supplementChildGrade(requestId: $requestId, actorId: $admin->id, childGrade: 3);
        $writer->approve(requestId: $requestId, actorId: $admin->id);

        expect(EnrollmentRequest::query()->findOrFail($requestId)->status)->toBe(EnrollmentRequestStatus::Approved);
    });
});

it('rejects child grade supplement when grade is already set', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id, childGrade: 4);

        expect(fn () => $writer->supplementChildGrade(requestId: $requestId, actorId: $admin->id, childGrade: 5))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('rejects invalid child grade values on supplement', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);

        expect(fn () => $writer->supplementChildGrade(requestId: $requestId, actorId: $admin->id, childGrade: 0))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('keeps approved requests from creating school enrollments', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->registerRequest(
            siteId: $site->id,
            parentName: 'Parent',
            phone: '+79990001122',
            actorId: $admin->id,
            childGrade: 5,
        );
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->approve(requestId: $requestId, actorId: $admin->id);

        expect(EnrollmentRequest::query()->findOrFail($requestId)->status)->toBe(EnrollmentRequestStatus::Approved)
            ->and(SchoolEnrollment::query()->where('school_id', $school->id)->count())->toBe(0);
    });
});

it('activates through EnrollmentService exactly once', function (): void {
    $student = User::factory()->create();
    $enrollmentId = (string) Str::uuid7();

    withShowcaseSchool(function ($school, $admin, $site) use ($student, $enrollmentId): void {
        $service = Mockery::mock(EnrollmentService::class);
        $service->shouldReceive('activate')->once()->andReturnUsing(function () use ($school, $student, $enrollmentId): EnrollmentData {
            SchoolEnrollment::factory()->create([
                'id' => $enrollmentId,
                'school_id' => $school->id,
                'student_id' => $student->id,
            ]);

            return new EnrollmentData(
                enrollmentId: $enrollmentId,
                studentId: $student->id,
                schoolId: $school->id,
                educationForm: 'full_time',
                entryBasis: 'initial',
                enrolledAt: '2026-09-01',
            );
        });
        app()->instance(EnrollmentService::class, $service);

        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->registerRequest(
            siteId: $site->id,
            parentName: 'Parent',
            phone: '+79990001122',
            actorId: $admin->id,
            childGrade: 1,
            studentUserId: $student->id,
        );
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->approve(requestId: $requestId, actorId: $admin->id);
        $writer->activate(
            requestId: $requestId,
            studentId: $student->id,
            educationForm: 'full_time',
            enrolledAt: '2026-09-01',
            actorId: $admin->id,
        );

        $request = EnrollmentRequest::query()->findOrFail($requestId);
        expect($request->status)->toBe(EnrollmentRequestStatus::Enrolled)
            ->and($request->enrollment_id)->toBe($enrollmentId);
    });
});

it('supports the walk-in four-edge staff sequence', function (): void {
    $student = User::factory()->create();

    withShowcaseSchool(function ($school, $admin, $site) use ($student): void {
        $service = Mockery::mock(EnrollmentService::class);
        $service->shouldReceive('activate')->once()->andReturnUsing(function () use ($school, $student): EnrollmentData {
            $enrollment = SchoolEnrollment::factory()->create([
                'school_id' => $school->id,
                'student_id' => $student->id,
            ]);

            return new EnrollmentData(
                enrollmentId: $enrollment->id,
                studentId: $student->id,
                schoolId: $school->id,
                educationForm: 'full_time',
                entryBasis: 'initial',
                enrolledAt: now()->toDateString(),
            );
        });
        app()->instance(EnrollmentService::class, $service);

        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->registerRequest(
            siteId: $site->id,
            parentName: 'Parent',
            phone: '+79990001122',
            actorId: $admin->id,
            childGrade: 7,
            studentUserId: $student->id,
        );
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->approve(requestId: $requestId, actorId: $admin->id);
        $writer->activate(
            requestId: $requestId,
            studentId: $student->id,
            educationForm: 'full_time',
            enrolledAt: now()->toDateString(),
            actorId: $admin->id,
        );

        expect(EnrollmentRequest::query()->findOrFail($requestId)->status)->toBe(EnrollmentRequestStatus::Enrolled);
    });
});

it('keeps future enrollment requests in approved without membership', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        $writer = app(ShowcaseWriter::class);
        $requestId = $writer->registerRequest(
            siteId: $site->id,
            parentName: 'Parent',
            phone: '+79990001122',
            actorId: $admin->id,
            childGrade: 1,
        );
        $writer->takeInReview(requestId: $requestId, actorId: $admin->id);
        $writer->approve(requestId: $requestId, actorId: $admin->id);

        expect(EnrollmentRequest::query()->findOrFail($requestId)->status)->toBe(EnrollmentRequestStatus::Approved)
            ->and(SchoolEnrollment::query()->where('school_id', $school->id)->count())->toBe(0);
    });
});

it('notifies school admins when a public request is created', function (): void {
    withShowcaseSchool(function ($school, $admin, $site): void {
        app(ShowcaseWriter::class)->submitRequest(siteId: $site->id, parentName: 'Parent', phone: '+79990001122');

        expect(DomainEventOutbox::query()->where('name', 'showcase.enrollment_request.created')->count())->toBe(1);
    });
});

dataset('allowedTransitions', [
    'new to contacted' => ['new', 'takeInReview', 'contacted'],
    'contacted to approved' => ['contacted', 'approve', 'approved'],
    'new to rejected' => ['new', 'reject', 'rejected'],
    'contacted to rejected' => ['contacted', 'reject', 'rejected'],
    'new to cancelled' => ['new', 'cancel', 'cancelled'],
    'approved to cancelled' => ['approved', 'cancel', 'cancelled'],
]);

it('walks allowed fsm transitions', function (string $from, string $action, string $expected): void {
    withShowcaseSchool(function ($school, $admin, $site) use ($from, $action, $expected): void {
        $writer = app(ShowcaseWriter::class);
        $request = EnrollmentRequest::factory()->create([
            'site_id' => $site->id,
            'school_id' => $school->id,
            'status' => $from,
            'child_grade' => in_array($from, ['contacted', 'approved'], true) ? 5 : null,
        ]);

        $writer->{$action}(requestId: $request->id, actorId: $admin->id);

        expect(EnrollmentRequest::query()->findOrFail($request->id)->status->value)->toBe($expected);
    });
})->with('allowedTransitions');

dataset('forbiddenTransitions', [
    'contacted to new' => ['contacted', 'takeInReview'],
    'approved to contacted' => ['approved', 'takeInReview'],
    'rejected to approve' => ['rejected', 'approve'],
    'enrolled to cancel' => ['enrolled', 'cancel'],
]);

it('rejects forbidden fsm transitions', function (string $from, string $action): void {
    withShowcaseSchool(function ($school, $admin, $site) use ($from, $action): void {
        $writer = app(ShowcaseWriter::class);
        $request = EnrollmentRequest::factory()->create([
            'site_id' => $site->id,
            'school_id' => $school->id,
            'status' => $from,
            'child_grade' => 5,
        ]);

        expect(fn () => $writer->{$action}(requestId: $request->id, actorId: $admin->id))
            ->toThrow(LogicException::class);
    });
})->with('forbiddenTransitions');
