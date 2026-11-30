<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum LegalEntityOwnerType: string
{
    case PlatformSeller = 'platform_seller';
    case Ministry = 'ministry';
    case Region = 'region';
    case School = 'school';
    case SchoolNetwork = 'school_network';
    case Tutor = 'tutor';
    case Parent = 'parent';
    case Student = 'student';

    public function isPerson(): bool
    {
        return in_array($this, [self::Tutor, self::Parent, self::Student], true);
    }

    public function allowsIndividual(): bool
    {
        return $this === self::Parent || $this === self::Student;
    }
}
