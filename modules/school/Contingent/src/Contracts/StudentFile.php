<?php

declare(strict_types=1);

namespace Contingent\Contracts;

final readonly class StudentFile
{
    /** @param list<array{id: string, level: string, kind: string, issued_on: string, blank_number: string}> $educationDocuments */
    public function __construct(
        public string $studentId,
        public array $educationDocuments,
        public StudentAcademicRecord $academicRecord,
    ) {}
}
