<?php

declare(strict_types=1);

namespace Clubs\Application\Overlap;

enum OverlapMode: string
{
    case Enforce = 'enforce';
    case Warn = 'warn';
    case Off = 'off';
}
