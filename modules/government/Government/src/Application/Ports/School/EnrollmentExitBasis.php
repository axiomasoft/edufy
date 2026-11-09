<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of Contingent/Domain/Enums/EnrollmentExitBasis (owner: school); calls stay within the school owner boundary. */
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
