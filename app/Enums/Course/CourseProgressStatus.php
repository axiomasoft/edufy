<?php

declare(strict_types=1);

namespace App\Enums\Course;

/**
 * Статус прохождения курса учеником.
 */
enum CourseProgressStatus: string
{
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Paused = 'paused';
    case Abandoned = 'abandoned';
}
