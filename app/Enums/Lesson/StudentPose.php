<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Поза ученика по данным edge-детекции: сидит, стоит или отсутствует в кадре.
 */
enum StudentPose: string
{
    case Sitting = 'sitting';
    case Standing = 'standing';
    case Absent = 'absent';
}
