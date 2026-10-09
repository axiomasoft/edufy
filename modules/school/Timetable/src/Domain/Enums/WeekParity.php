<?php

declare(strict_types=1);

namespace Timetable\Domain\Enums;

enum WeekParity: string
{
    case Any = 'any';
    case Odd = 'odd';
    case Even = 'even';
}
