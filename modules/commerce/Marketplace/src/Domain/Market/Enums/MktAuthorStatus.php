<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktAuthorStatus: string
{
    case Draft = 'draft';
    case PendingVerification = 'pending_verification';
    case Verified = 'verified';
    case Suspended = 'suspended';
    case Archived = 'archived';
}
