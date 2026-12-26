<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Enums;

/** Legal rights basis governing knowledge-base material retention and publication. */
enum RightsBasis: string
{
    case Owned = 'owned';
    case Licensed = 'licensed';
    case PublicDomain = 'public_domain';
    case StatutoryException = 'statutory_exception';
}
