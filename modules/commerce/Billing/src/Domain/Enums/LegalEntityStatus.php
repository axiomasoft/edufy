<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum LegalEntityStatus: string
{
    case Draft = 'draft';
    case Verified = 'verified';
    case ActiveIndividual = 'active_individual';
    case Suspended = 'suspended';
    case Archived = 'archived';

    /** @return list<string> */
    public static function activeValues(): array
    {
        return [self::Draft->value, self::Verified->value, self::ActiveIndividual->value, self::Suspended->value];
    }
}
