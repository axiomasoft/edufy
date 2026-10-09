<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance\Enums;

enum RknVerdict: string
{
    case Pending = 'pending';
    case Allowed = 'allowed';
    case Restricted = 'restricted';
    case Prohibited = 'prohibited';
}
