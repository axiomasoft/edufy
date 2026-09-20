<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum StudentTransferStatus: string
{
    case Draft = 'draft';
    case PendingDonor = 'pending_donor';
    case PendingRecipient = 'pending_recipient';
    case Approved = 'approved';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
