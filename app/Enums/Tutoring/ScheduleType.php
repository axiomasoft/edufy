<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Тип расписания занятия: повторяющееся или разовое.
 */
enum ScheduleType: string
{
    case Recurring = 'recurring';
    case OneTime = 'one_time';
}
