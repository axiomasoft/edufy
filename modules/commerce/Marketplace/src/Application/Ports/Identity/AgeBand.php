<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AgeBand (owner: identity); owner protocol integration pending. */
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
