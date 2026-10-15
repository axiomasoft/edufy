<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

/** C3.2: domain view of the course facts a course listing needs; served by the Learning CourseReader port. */
interface CourseCompleteness
{
    public function hasPublishableCourse(string $courseId): bool;
}
