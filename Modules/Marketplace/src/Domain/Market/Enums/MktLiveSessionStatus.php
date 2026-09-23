<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktLiveSessionStatus: string
{
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
