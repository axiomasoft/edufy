<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum MessagePermission: string
{
    case Allowed = 'allowed';
    case OwnClassOnly = 'own_class_only';
    case OwnClubOnly = 'own_club_only';
    case Forbidden = 'forbidden';
}
