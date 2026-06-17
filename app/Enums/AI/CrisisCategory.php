<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Категория кризисного сигнала (F-SAFE-1).
 */
enum CrisisCategory: string
{
    case SelfHarm = 'self_harm';
    case Violence = 'violence';
    case Abuse = 'abuse';
    case SevereDistress = 'severe_distress';
}
