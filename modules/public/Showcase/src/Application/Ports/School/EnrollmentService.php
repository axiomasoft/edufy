<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\School;

/** Enrollment activation owned by school. */
interface EnrollmentService
{
    public function activate(
        string $studentId,
        string $schoolId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
        ?string $operationId = null,
    ): EnrollmentData;
}
