<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum GiaEntranceTestResult: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Retake = 'retake';
}
