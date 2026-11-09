<?php

declare(strict_types=1);

use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use SchoolOrg\Tests\Support\SchoolContextResolver;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Database\Factories\SiteRecords;
use Showcase\Domain\Models\EnrollmentRequest;

// C1.1: split from modules/school/Contingent/tests/Feature/Enrollment/ActivateEnrollmentTest.php. The public showcase
// request (Showcase, public service) activates a school enrollment across a service boundary: it is a cross-service
// scenario of the showcase owner (pending:C6.1), not a Contingent component test.
require_once dirname(__DIR__, 3).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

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
