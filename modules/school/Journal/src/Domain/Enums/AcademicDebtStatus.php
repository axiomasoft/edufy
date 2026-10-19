<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum AcademicDebtStatus: string
{
    case Open = 'open';
    case Liquidated = 'liquidated';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
