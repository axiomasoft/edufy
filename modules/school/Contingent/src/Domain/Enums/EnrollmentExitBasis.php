<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum EnrollmentExitBasis: string
{
    case Transfer = 'transfer';
    case Graduation = 'graduation';
    case ParentDecision = 'parent_decision';
    case FamilyEducation = 'family_education';
    case Unknown = 'unknown';
    case Other = 'other';
    case SchoolDecision = 'school_decision';
}
