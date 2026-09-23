<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum DebtAttemptResult: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case NoShow = 'no_show';
}
