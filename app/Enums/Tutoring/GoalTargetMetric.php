<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Метрика, по которой измеряется достижение цели: мастерство по теме, число завершённых
 * уроков или снижение числа ошибок.
 */
enum GoalTargetMetric: string
{
    case Mastery = 'mastery';
    case CompletedLessons = 'completed_lessons';
    case ErrorReduction = 'error_reduction';
}
