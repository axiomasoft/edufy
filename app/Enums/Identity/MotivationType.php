<?php

declare(strict_types=1);

namespace App\Enums\Identity;

/**
 * Тип мотивации ученика — как ИИ-репетитор подаёт прогресс: шкалы, соревнование или истории.
 */
enum MotivationType: string
{
    case ProgressBars = 'progress_bars';
    case Competition = 'competition';
    case Stories = 'stories';
}
