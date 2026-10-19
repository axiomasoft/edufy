<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum SanctionStatus: string
{
    case Active = 'active';
    case Revoked = 'revoked';
    case Expired = 'expired';
}
