<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum RussianAccountKind: string
{
    case BankSettlement = 'bank_settlement';
    case TreasuryEks = 'treasury_eks';
    case TreasuryAccount = 'treasury_account';
    case PersonalTreasury = 'personal_treasury';
}
