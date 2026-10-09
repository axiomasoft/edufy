<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum AbsenceEpisodeStatus: string
{
    case Declared = 'declared';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
