<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum GradeScaleType: string
{
    case Numeric5 = 'numeric_5';
    case Numeric10 = 'numeric_10';
    case Numeric100 = 'numeric_100';
    case Percent = 'percent';
    case Letter = 'letter';
    case PassFail = 'pass_fail';
    case Custom = 'custom';
}
