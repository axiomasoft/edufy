<?php

declare(strict_types=1);

namespace Government\Contracts;

enum MinistryVisibilityTarget: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Parent = 'parent';
    case SchoolAdministration = 'school_administration';
    case SchoolOrganization = 'school_organization';
    case SchoolOutsideJurisdiction = 'school_outside_jurisdiction';
    case TutoringContour = 'tutoring_contour';
}
