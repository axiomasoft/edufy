<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum AgeRating: string
{
    case ZeroPlus = '0+';
    case SixPlus = '6+';
    case TwelvePlus = '12+';
    case SixteenPlus = '16+';
    case EighteenPlus = '18+';

    public function severity(): int
    {
        return match ($this) {
            self::ZeroPlus => 0,
            self::SixPlus => 1,
            self::TwelvePlus => 2,
            self::SixteenPlus => 3,
            self::EighteenPlus => 4,
        };
    }

    public static function max(?self $left, ?self $right): ?self
    {
        if ($left === null) {
            return $right;
        }

        if ($right === null) {
            return $left;
        }

        return $left->severity() >= $right->severity() ? $left : $right;
    }
}
