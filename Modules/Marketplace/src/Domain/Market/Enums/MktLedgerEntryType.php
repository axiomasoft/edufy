<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktLedgerEntryType: string
{
    case SaleIncome = 'sale_income';
    case RefundReversal = 'refund_reversal';
    case Payout = 'payout';
    case Adjustment = 'adjustment';
}
