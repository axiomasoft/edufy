<?php

declare(strict_types=1);

namespace App\Enums\Course;

/**
 * Тип шага курса: теория, пример, задача, тест или повторение.
 */
enum CourseStepType: string
{
    case Theory = 'theory';
    case Example = 'example';
    case Task = 'task';
    case Test = 'test';
    case Review = 'review';
}
