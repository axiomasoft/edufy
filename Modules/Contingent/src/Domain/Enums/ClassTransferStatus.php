<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum ClassTransferStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Reassigned = 'reassigned';
    case Cancelled = 'cancelled';
}
