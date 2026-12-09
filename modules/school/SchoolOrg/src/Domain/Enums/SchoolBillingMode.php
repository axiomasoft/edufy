<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

use SchoolOrg\Domain\Exceptions\IncompatibleSchoolBillingModeException;

enum SchoolBillingMode: string
{
    case MinistryDelegated = 'ministry_delegated';
    case DelegatedPlusTopup = 'delegated_plus_topup';
    case SelfPay = 'self_pay';

    public function assertCompatibleWith(SchoolOwnershipKind $kind): void
    {
        if (! $kind->isCompatibleWith($this)) {
            throw new IncompatibleSchoolBillingModeException($kind, $this);
        }
    }

    public function resolvedFundingPolicy(SchoolOwnershipKind $kind): string
    {
        $this->assertCompatibleWith($kind);

        return match ($this) {
            self::MinistryDelegated, self::DelegatedPlusTopup => $this->value,
            self::SelfPay => 'self_pay_'.$kind->value,
        };
    }

    public function allowsDelegatedMinistrySpend(SchoolOwnershipKind $kind): bool
    {
        return $kind->isCompatibleWith($this) && $this !== self::SelfPay;
    }

    public function requiresSchoolBillingProfile(): bool
    {
        return $this !== self::MinistryDelegated;
    }
}
