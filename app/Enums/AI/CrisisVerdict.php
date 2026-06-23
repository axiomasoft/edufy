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

    /**
     * Допустимые строковые значения вердикта — для правила валидации Rule::in.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
