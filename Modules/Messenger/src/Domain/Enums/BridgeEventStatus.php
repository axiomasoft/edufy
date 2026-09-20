<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum BridgeEventStatus: string
{
    case Delivered = 'delivered';
    case Skipped = 'skipped';
    case Failed = 'failed';
}
