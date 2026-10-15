<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Learning;

use Marketplace\Domain\Market\Services\CourseCompleteness;

/**
 * C3.2: consumer port of owner learning (Tutoring). Whether a course exists and has at least one step, so a course
 * listing may go to moderation. Learning is a skeleton without a course operation: the adapter is unavailable and the
 * listing stays blocked (never treated as complete).
 */
interface CourseReader extends CourseCompleteness {}
