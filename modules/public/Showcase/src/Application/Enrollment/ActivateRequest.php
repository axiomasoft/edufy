<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use LogicException;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class ActivateRequest
{
    public function __construct(
        private EnrollmentService $enrollments,
        private ShowcaseWriter $writer,
    ) {}

    public function execute(
        string $requestId,
        string $studentId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): void {
        $request = EnrollmentRequest::query()->findOrFail($requestId);

        if ($request->status !== EnrollmentRequestStatus::Approved) {
            throw new LogicException('Only approved enrollment requests can be activated.');
        }

        $schoolId = $request->school_id;
        if ($schoolId === '') {
            throw new LogicException('Enrollment request school identifier must be a UUID string.');
        }

        $enrollment = $this->enrollments->activate(
            studentId: $studentId,
            schoolId: $schoolId,
            educationForm: $educationForm,
            enrolledAt: $enrolledAt,
            actorId: $actorId,
            classId: $classId,
            entryOrderId: $entryOrderId,
        );

        $this->writer->finalizeActivation(
            requestId: $requestId,
            enrollmentId: $enrollment->enrollmentId,
            actorId: $actorId,
        );
    }
}
