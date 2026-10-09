<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum PaymentProvider: string
{
    case Yookassa = 'yookassa';
    case Sbp = 'sbp';
    case BankTransfer = 'bank_transfer';
    case Manual = 'manual';
}
