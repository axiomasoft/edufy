<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of Contingent/Domain/Enums/EnrollmentEntryBasis (owner: school); disposition pending:C1.1 (A2.5). */
enum EnrollmentEntryBasis: string
{
    case Initial = 'initial';
    case TransferIn = 'transfer_in';
    case ReEnrollment = 're_enrollment';
}
