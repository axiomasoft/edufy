<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Learning\CourseReader;

/** content (Tutoring) has no course capability (behavior_status=skeleton_not_implemented); every call throws before any SQL/IO. */
final class LearningCourseReader implements CourseReader
{
    public function hasPublishableCourse(string $courseId): bool
    {
        throw new CapabilityUnavailable('commerce.learning.course_reader.has_publishable_course', 'content', 'skeleton_not_implemented');
    }
}
