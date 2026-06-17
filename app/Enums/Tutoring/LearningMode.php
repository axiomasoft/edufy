<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Режим обучения ученика в репетиторстве: по учебнику, по сборнику задач,
 * по платформенному курсу или смешанный.
 */
enum LearningMode: string
{
    case Textbook = 'textbook';
    case ProblemSet = 'problem_set';
    case PlatformCourse = 'platform_course';
    case Mixed = 'mixed';
}
