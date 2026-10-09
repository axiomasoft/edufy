<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/EnrollmentData (owner: school); disposition pending:C1.1 (A2.5). */
final readonly class EnrollmentData
{
    public function __construct(
        public string $enrollmentId,
        public string $studentId,
        public string $schoolId,
        public string $educationForm,
        public string $entryBasis,
        public string $enrolledAt,
        public ?string $classEnrollmentId = null,
    ) {}
}
