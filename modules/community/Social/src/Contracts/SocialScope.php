<?php

declare(strict_types=1);

namespace Social\Contracts;

enum SocialScope: string
{
    case Direct = 'direct';
    case Group = 'group';
    case Contour = 'contour';
    case Platform = 'platform';
    case Public = 'public';

    public function rank(): int
    {
        return match ($this) {
            self::Direct => 0,
            self::Group => 1,
            self::Contour => 2,
            self::Platform => 3,
            self::Public => 4,
        };
    }
}
