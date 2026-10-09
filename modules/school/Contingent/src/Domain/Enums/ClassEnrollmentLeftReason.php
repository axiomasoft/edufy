<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum ClassEnrollmentLeftReason: string
{
    case YearEnd = 'year_end';
    case ClassTransfer = 'class_transfer';
    case SchoolTransfer = 'school_transfer';
    case AcademicLeave = 'academic_leave';
    case Withdrawal = 'withdrawal';
    case AttestationEnd = 'attestation_end';
    case Graduation = 'graduation';
    case FormChange = 'form_change';
    case DebtNotLiquidated = 'debt_not_liquidated';
}
