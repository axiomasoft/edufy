<?php

declare(strict_types=1);

namespace Messenger\Contracts\Bridge;

enum BridgeIngestResult: string
{
    case Delivered = 'delivered';
    case Skipped = 'skipped';
    case Failed = 'failed';
}
