<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubKind: string
{
    case Sport = 'sport';
    case Arts = 'arts';
    case Science = 'science';
    case Tech = 'tech';
    case Language = 'language';
    case Other = 'other';
}
