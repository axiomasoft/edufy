<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

enum SchoolOwnershipKind: string
{
    case PublicMunicipal = 'public_municipal';
    case PublicRegional = 'public_regional';
    case PublicFederal = 'public_federal';
    case Autonomous = 'autonomous';
    case Private = 'private';

    public function isPublic(): bool
    {
        return match ($this) {
            self::PublicMunicipal, self::PublicRegional, self::PublicFederal => true,
            self::Autonomous, self::Private => false,
        };
    }

    public function isCompatibleWith(SchoolBillingMode $mode): bool
    {
        return match ($mode) {
            SchoolBillingMode::SelfPay => ! $this->isPublic(),
            SchoolBillingMode::MinistryDelegated, SchoolBillingMode::DelegatedPlusTopup => $this !== self::Private,
        };
    }
}
