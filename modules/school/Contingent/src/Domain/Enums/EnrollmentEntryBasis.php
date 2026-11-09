<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum EnrollmentEntryBasis: string
{
    case Initial = 'initial';
    case TransferIn = 'transfer_in';
    case ReEnrollment = 're_enrollment';
}
