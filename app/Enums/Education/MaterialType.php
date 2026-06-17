<?php

declare(strict_types=1);

namespace App\Enums\Education;

/**
 * Тип учебного материала в глобальном каталоге: учебник, рабочая тетрадь, курс,
 * дополнение или сборник задач.
 */
enum MaterialType: string
{
    case Textbook = 'textbook';
    case Workbook = 'workbook';
    case Course = 'course';
    case Supplement = 'supplement';
    case ProblemSet = 'problem_set';
}
