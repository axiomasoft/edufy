<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Режим урока: школьный (помощь с ДЗ) или репетиторский (самостоятельное обучение).
 */
enum LessonType: string
{
    case School = 'school';
    case Tutoring = 'tutoring';
}
