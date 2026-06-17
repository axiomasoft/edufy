<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Статус расписания занятий.
 */
enum ScheduleStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
}
