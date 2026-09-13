<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum BehaviorSeverity: string
{
    case Info = 'info';
    case Minor = 'minor';
    case Major = 'major';
}
