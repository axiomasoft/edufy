<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum TaxRegime: string
{
    case Osno = 'osno';
    case Usn6 = 'usn_6';
    case Usn15 = 'usn_15';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';
    case VatExemptEdu149 = 'vat_exempt_edu_149';
    case Npd = 'npd';
    case IndividualNone = 'individual_none';
}
