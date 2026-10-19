<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Enums;

enum AiSessionStatus: string
{
    case Active = 'active';
    case Ended = 'ended';
    case Aborted = 'aborted';
    case Expired = 'expired';
}
