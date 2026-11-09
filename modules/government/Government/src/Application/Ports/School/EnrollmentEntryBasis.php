<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of Contingent/Domain/Enums/EnrollmentEntryBasis (owner: school); calls stay within the school owner boundary. */
enum EnrollmentEntryBasis: string
{
    case Initial = 'initial';
    case TransferIn = 'transfer_in';
    case ReEnrollment = 're_enrollment';
}
