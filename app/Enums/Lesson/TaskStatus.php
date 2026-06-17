<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Статус решения задачи в сессии.
 */
enum TaskStatus: string
{
    case InProgress = 'in_progress';
    case Solved = 'solved';
    case Abandoned = 'abandoned';
    case NeedsReview = 'needs_review';
}
