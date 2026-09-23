<?php

declare(strict_types=1);

namespace Timetable\Contracts;

final readonly class LessonPeriodRequest
{
    public function __construct(public string $periodId, public string $date) {}
}
