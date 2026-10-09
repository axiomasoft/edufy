<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktListingStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Published = 'published';
    case Hidden = 'hidden';
    case Withdrawn = 'withdrawn';
    case Removed = 'removed';
}
