<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Вердикт ручного ревью кризисного события (питает eval-набор детекции).
 */
enum CrisisVerdict: string
{
    case TruePositive = 'true_positive';
    case FalsePositive = 'false_positive';
}
