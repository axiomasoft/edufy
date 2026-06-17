<?php

declare(strict_types=1);

namespace App\Enums\Organization;

/**
 * Тарифный план школы. Влияет на лимиты и набор функций в B2B-направлении.
 */
enum SchoolPlan: string
{
    case Pilot = 'pilot';
    case School = 'school';
    case Enterprise = 'enterprise';
}
