<?php

declare(strict_types=1);

namespace Identity\Contracts;

enum AgeBand: string
{
    case Child = 'child';
    case Teen = 'teen';
    case Adult = 'adult';
    case Unknown = 'unknown';

    public function isMinor(): bool
    {
        return $this !== self::Adult;
    }
}
