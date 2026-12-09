<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum LegalEntityKind: string
{
    case Individual = 'individual';
    case SelfEmployedNpd = 'self_employed_npd';
    case Ip = 'ip';
    case LlcPrivate = 'llc_private';
    case NonprofitEdu = 'nonprofit_edu';
    case StateBudgetInstitution = 'state_budget_institution';
    case MinistryGbs = 'ministry_gbs';
}
