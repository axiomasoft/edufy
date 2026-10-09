<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktPurchaseStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Refunded = 'refunded';
    case Revoked = 'revoked';
}
