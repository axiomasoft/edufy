<?php

declare(strict_types=1);

namespace App\Enums\Analytics;

/**
 * Тип родительского дашборда: школьный, репетиторский или объединённый.
 */
enum DashboardType: string
{
    case School = 'school';
    case Tutoring = 'tutoring';
    case Combined = 'combined';
}
