<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AgeBand (owner: identity); owning Identity protocol pending. */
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
