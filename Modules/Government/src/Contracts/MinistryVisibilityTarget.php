<?php

declare(strict_types=1);

namespace Government\Contracts;

enum MinistryVisibilityTarget
{
    case Student;
    case Teacher;
    case Parent;
    case SchoolAdministration;
    case SchoolOrganization;
    case SchoolOutsideJurisdiction;
    case TutoringContour;
}
