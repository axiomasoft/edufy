<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Enums;

enum KbEntryMode: string
{
    case Additive = 'additive';
    case Override = 'override';
}
