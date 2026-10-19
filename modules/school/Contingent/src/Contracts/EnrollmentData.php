<?php

declare(strict_types=1);

namespace Contingent\Contracts;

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
