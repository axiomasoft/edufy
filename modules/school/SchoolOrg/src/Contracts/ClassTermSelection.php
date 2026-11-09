<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use InvalidArgumentException;

/** Selected intent only. Neither existence, current owner facts nor report authority. */
final readonly class ClassTermSelection
{
    public function __construct(
        public string $schoolId,
        public string $classId,
        public string $academicYearId,
        public string $termId,
    ) {
        foreach ([$schoolId, $classId, $academicYearId, $termId] as $id) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id) !== 1) {
                throw new InvalidArgumentException('Class term selection requires canonical UUIDs.');
            }
        }
    }

    /** @return array<string, string> */
    public function ids(): array
    {
        return ['school_id' => $this->schoolId, 'class_id' => $this->classId,
            'academic_year_id' => $this->academicYearId, 'term_id' => $this->termId];
    }
}
