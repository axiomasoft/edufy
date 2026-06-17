<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Жизненный цикл урока: scheduled → active → completed/missed/cancelled; active → interrupted
 * при технической ошибке.
 */
enum LessonStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Completed = 'completed';
    case Missed = 'missed';
    case Cancelled = 'cancelled';
    case Interrupted = 'interrupted';
}
