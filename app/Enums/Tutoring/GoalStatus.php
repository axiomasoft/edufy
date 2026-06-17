<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Статус учебной цели.
 */
enum GoalStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
}
