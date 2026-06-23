<?php

declare(strict_types=1);

namespace App\Enums\Report;

use Carbon\CarbonImmutable;

/**
 * Окно агрегации родительского отчёта. Дефолт — неделя (US: «отчёт за период»).
 * Неподдерживаемое значение отсекается валидацией query (Enum-правило → 422).
 */
enum ReportPeriod: string
{
    case Week = 'week';
    case Month = 'month';

    /**
     * Начало окна относительно «сейчас». Граница окна — [since, now]: считаем сессии,
     * стартовавшие не раньше since. Месяц — 30 дней назад, неделя — 7 дней назад
     * (скользящее окно, а не календарная неделя/месяц — проще и предсказуемее для MVP).
     */
    public function since(CarbonImmutable $now): CarbonImmutable
    {
        return match ($this) {
            self::Week => $now->subWeek(),
            self::Month => $now->subMonth(),
        };
    }
}
