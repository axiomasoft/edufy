<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Приоритет учебной цели.
 */
enum GoalPriority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
