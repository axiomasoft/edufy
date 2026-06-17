<?php

declare(strict_types=1);

namespace App\Enums\Course;

/**
 * Где доступен платформенный курс: в школьном режиме, репетиторском или обоих.
 */
enum CourseScope: string
{
    case School = 'school';
    case Tutoring = 'tutoring';
    case Both = 'both';
}
