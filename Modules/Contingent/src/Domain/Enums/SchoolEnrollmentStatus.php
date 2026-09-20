<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum SchoolEnrollmentStatus: string
{
    case Active = 'active';
    case AcademicLeave = 'academic_leave';
    case Left = 'left';
}
