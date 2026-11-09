<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum GiaAdmissionStatus: string
{
    case Pending = 'pending';
    case Admitted = 'admitted';
    case Refused = 'refused';
}
