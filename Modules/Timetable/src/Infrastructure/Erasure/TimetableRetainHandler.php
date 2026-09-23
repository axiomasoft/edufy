<?php

declare(strict_types=1);

namespace Timetable\Infrastructure\Erasure;

use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class TimetableRetainHandler implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'DP-08, инв. 55: прошлые факты расписания сохраняются в учебном архиве.');
    }
}
